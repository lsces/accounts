<?php
/**
 * One account. The default display is its statement: every line in date order with money out, money in
 * and a running balance, paginated, optionally for one tax year (the running balance is still the true
 * one). The xref grid, read only, is on the edit page.
 *
 * @package accounts
 */

namespace Bitweaver\Accounts;

use Bitweaver\KernelTools;

require_once '../kernel/includes/setup_inc.php';

global $gBitSystem, $gBitSmarty, $gBitUser;

$gBitSystem->verifyPackage( 'accounts' );
$gBitSystem->verifyPermission( 'p_accounts_view' );

$gContent = AccountsAccount::loadFor( (int)( $_REQUEST['content_id'] ?? 0 ) );
$gContent->load();
if( !$gContent->isValid() ) {
	$gBitSystem->fatalError( KernelTools::tra( 'No valid account specified.' ) );
}

const STATEMENT_PAGE_SIZE = 20;

// Actions: planned payment paid (Planned tab); and on the Unreconciled tab, transaction matched by hand to a statement line; marked paid by mistake).
if( $gBitUser->hasPermission( 'p_accounts_update' ) && !( $gContent instanceof AccountsPaypal ) && ( !empty( $_POST['mark_paid'] ) || !empty( $_POST['reconcile_unrec'] ) || !empty( $_POST['discard_unrec'] ) ) ) {
	$tz0 = $gBitUser->getUserTimezone();
	if( !empty( $_POST['mark_paid'] ) ) {
		$gContent->markPaid( (int)$_POST['mark_paid'], $tz0 );
	} elseif( !empty( $_POST['reconcile_unrec'] ) ) {
		$unrecId = (int)$_POST['reconcile_unrec'];
		$lineId = (int)( $_POST['line'][$unrecId] ?? 0 );
		if( $lineId && $gContent->getLine( $lineId ) ) {
			$gContent->endUnreconciled( $unrecId, $lineId );
		}
	} else {
		$gContent->endUnreconciled( (int)$_POST['discard_unrec'] );
	}
	header( 'Location: '.ACCOUNTS_PKG_URL.'view_account.php?content_id='.(int)$gContent->mContentId.'&tab=unreconciled' );
	die;
}

// A PayPal funding or payout line paired by hand with a bank line that mentions PayPal.
if( $gContent instanceof AccountsPaypal && $gBitUser->hasPermission( 'p_accounts_update' ) && !empty( $_POST['link_paypal'] ) ) {
	$ppId = (int)$_POST['link_paypal'];
	$bankId = (int)( $_POST['bank'][$ppId] ?? 0 );
	$ppLines = AccountsPaypalLink::paypalLines( $gContent );
	$byTxn = $byId = [];
	foreach( $ppLines as $l ) {
		$byId[$l['xref_id']] = $l;
		if( !empty( $l['data']['txn'] ) ) {
			$byTxn[(string)$l['data']['txn']] = $l;
		}
	}
	$bankById = array_column( array_filter( AccountsPaypalLink::bankLines(), fn( $b ) => !$b['linked'] ), null, 'xref_id' );
	if( isset( $byId[$ppId], $bankById[$bankId] ) ) {
		AccountsPaypalLink::link( $gContent, $byId[$ppId], $bankById[$bankId], $byTxn );
	}
	header( 'Location: '.ACCOUNTS_PKG_URL.'view_account.php?content_id='.(int)$gContent->mContentId );
	die;
}

$all = $gContent->getStatementLines( $gBitUser->getUserTimezone() );
$taxYears = array_values( array_unique( array_column( $all, 'taxYear' ) ) );
rsort( $taxYears );
$ty = (string)( $_REQUEST['ty'] ?? '' );
if( !in_array( $ty, $taxYears, true ) ) {
	$ty = '';
}
$lines = $ty === '' ? $all : array_values( array_filter( $all, fn( $l ) => $l['taxYear'] === $ty ) );

$lines = array_reverse( $lines );   // newest first; each line keeps the balance it was computed with, oldest to newest
$total = count( $lines );
$pages = max( 1, (int)ceil( $total / STATEMENT_PAGE_SIZE ) );
// The standard {pagination} bar links with page=N and its Go-to-page box posts list_page=N.
$page = min( $pages, max( 1, (int)( $_REQUEST['list_page'] ?? $_REQUEST['page'] ?? 1 ) ) );
$rows = array_slice( $lines, ( $page - 1 ) * STATEMENT_PAGE_SIZE, STATEMENT_PAGE_SIZE );

$opening = $gContent->getOpening();
$fmt = fn( $v ) => $v === '' ? '' : number_format( (float)$v, 2 );
foreach( $rows as &$r ) {
	$r['out'] = $fmt( $r['out'] );
	$r['in'] = $fmt( $r['in'] );
	$r['balance'] = $fmt( $r['balance'] );
}
unset( $r );

// This account's own forecast: its planned lines for the next 12 weeks, the balance carried on from where it stands now.
$planRows = $unrecRows = [];
if( !( $gContent instanceof AccountsPaypal ) ) {
	$cur = $gContent->getCurrentBalance( $gBitUser->getUserTimezone() );
	$running = $cur['amount'];
	$tz = $gBitUser->getUserTimezone();
	$unpaid = $gContent->getUnpaid( ( new \DateTime( 'today', $tz ) )->modify( '+84 days' )->getTimestamp(), $tz );
	$money = fn( $a ) => [ 'out' => bccomp( $a, '0', 2 ) < 0 ? number_format( (float)ltrim( $a, '-' ), 2 ) : '', 'in' => bccomp( $a, '0', 2 ) > 0 ? number_format( (float)$a, 2 ) : '' ];
	foreach( $unpaid as $o ) {
		$running = bcadd( $running, $o['amount'], 2 );
		$planRows[] = [ 'date' => ( new \DateTime( '@'.$o['when'] ) )->setTimezone( $tz )->format( 'D j M Y' ), 'description' => $o['description'], 'xref_id' => $o['xref_id'], 'movable' => $o['movable'], 'overdue' => $o['overdue'],
			'balance' => number_format( (float)$running, 2 ) ] + $money( $o['amount'] );
	}
	// Marked paid, waiting for the statement line. Each offers the statement lines it could be, same amount first, for the odd one the import cannot pair.
	$matched = $gContent->matchedLineIds();
	// In the statement list they carry its balance on, oldest first, from the last statement line (or the opening balance).
	$carried = $all ? end( $all )['balance'] : (string)( $gContent->getOpening()['amount'] ?? '0' );
	foreach( $gContent->getUnreconciled() as $u ) {
		$cands = [];
		foreach( $all as $l ) {
			$days = AccountsReconcile::daysBetween( $u['date'], $l['epoch'] );
			if( !isset( $matched[$l['xref_id']] ) && $days >= -AccountsReconcile::DAYS_BEFORE && $days <= 30 ) {
				$cands[] = [ 'xref_id' => $l['xref_id'], 'exact' => bccomp( $l['amount'], $u['amount'], 2 ) === 0, 'label' => $l['date'].'  '.$l['desc'].'  '.number_format( (float)$l['amount'], 2 ) ];
			}
		}
		usort( $cands, fn( $a, $b ) => (int)$b['exact'] <=> (int)$a['exact'] );
		$carried = bcadd( $carried, $u['amount'], 2 );
		$unrecRows[] = [ 'xref_id' => $u['xref_id'], 'balance' => number_format( (float)$carried, 2 ), 'iso' => ( new \DateTime( '@'.$u['date'] ) )->setTimezone( $tz )->format( 'Y-m-d' ), 'date' => ( new \DateTime( '@'.$u['date'] ) )->setTimezone( $tz )->format( 'D j M Y' ), 'description' => $u['description'],
			'cands' => array_slice( $cands, 0, 25 ) ] + $money( $u['amount'] );
	}
	$gBitSmarty->assign( 'planNow', number_format( (float)$cur['amount'], 2 ) );
}
// PayPal ledger: what has no partner on the bank side yet, and the other way round.
$ppUnmatched = $bankUnmatched = [];
if( $gContent instanceof AccountsPaypal ) {
	$tzp = $gBitUser->getUserTimezone();
	$bankFree = array_values( array_filter( AccountsPaypalLink::bankLines(), fn( $b ) => !$b['linked'] ) );
	foreach( AccountsPaypalLink::unlinkedPaypal( AccountsPaypalLink::paypalLines( $gContent ) ) as $l ) {
		$cands = [];
		foreach( $bankFree as $b ) {
			$days = AccountsReconcile::daysBetween( $l['date'], $b['epoch'] );
			if( $days >= -14 && $days <= 30 ) {   // a bank line can be dated well before PayPal's own record, as with a refund that was authorised first
				$cands[] = [ 'xref_id' => $b['xref_id'], 'exact' => bccomp( $l['amount'], bcmul( $b['amount'], '-1', 2 ), 2 ) === 0,
					'label' => $b['account'].'  '.( new \DateTime( '@'.$b['epoch'] ) )->setTimezone( $tzp )->format( 'j M' ).'  '.$b['desc'].'  '.number_format( (float)$b['amount'], 2 ) ];
			}
		}
		usort( $cands, fn( $a, $b ) => (int)$b['exact'] <=> (int)$a['exact'] );
		$ppUnmatched[] = [ 'xref_id' => $l['xref_id'], 'date' => ( new \DateTime( '@'.$l['date'] ) )->setTimezone( $tzp )->format( 'D j M Y' ), 'item' => $l['item'],
			'name' => (string)( $l['data']['name'] ?? '' ), 'amount' => number_format( (float)$l['amount'], 2 ), 'cands' => array_slice( $cands, 0, 25 ) ];
	}
	foreach( $bankFree as $b ) {
		$bankUnmatched[] = [ 'date' => ( new \DateTime( '@'.$b['epoch'] ) )->setTimezone( $tzp )->format( 'D j M Y' ), 'account' => $b['account'], 'desc' => $b['desc'], 'amount' => number_format( (float)$b['amount'], 2 ) ];
	}
}
$gBitSmarty->assign( 'ppUnmatched',   $ppUnmatched );
$gBitSmarty->assign( 'bankUnmatched', $bankUnmatched );
$gBitSmarty->assign( 'isPaypalAcct',  $gContent instanceof AccountsPaypal );
$gBitSmarty->assign( 'planRows',  $planRows );
$gBitSmarty->assign( 'unrecRows', $unrecRows );
$gBitSmarty->assign( 'gContent',   $gContent );
$gBitSmarty->assign( 'contactLink', $gContent->getContactLink() );
$gBitSmarty->assign( 'canUpdate',  $gBitUser->hasPermission( 'p_accounts_update' ) );
$gBitSmarty->assign( 'canPlan',    !( $gContent instanceof AccountsPaypal ) && $gBitUser->hasPermission( 'p_accounts_update' ) );
$gBitSmarty->assign( 'canImport',  in_array( $gContent::GUID, [ AccountsAccount::GUID, AccountsPaypal::GUID ], true ) && $gBitUser->hasPermission( 'p_accounts_create' ) );
$gBitSmarty->assign( 'filled',     (int)( $_REQUEST['filled'] ?? 0 ) );
$gBitSmarty->assign( 'rows',       $rows );
$gBitSmarty->assign( 'total',      $total );
$gBitSmarty->assign( 'page',       $page );
$gBitSmarty->assign( 'pages',      $pages );
$listHash = [ 'max_records' => STATEMENT_PAGE_SIZE, 'cant' => $total, 'offset' => ( $page - 1 ) * STATEMENT_PAGE_SIZE, 'find' => '', 'page' => $page ];
\Bitweaver\BitBase::postGetList( $listHash );
$listHash['listInfo']['parameters'] = [ 'content_id' => $gContent->mContentId, 'ty' => $ty ];
$gBitSmarty->assign( 'listInfo',   $listHash['listInfo'] );
$gBitSmarty->assign( 'taxYears',   $taxYears );
// Ticked items head the statement list (newest first) on its first page, when showing all years or the newest.
$gBitSmarty->assign( 'listUnrec',  $page === 1 && ( $ty === '' || $ty === ( $taxYears[0] ?? '' ) ) ? array_reverse( $unrecRows ) : [] );
$gBitSmarty->assign( 'unrecCount', count( $unrecRows ) );
$gBitSmarty->assign( 'ty',         $ty );
$gBitSmarty->assign( 'opening',    $opening ? number_format( (float)$opening['amount'], 2 ) : null );
$gBitSmarty->assign( 'closing',    $all ? $fmt( end( $all )['balance'] ) : '' );

$gBitSystem->display( 'bitpackage:accounts/view_account.tpl', KernelTools::tra( 'Account' ).': '.$gContent->getTitle() );
