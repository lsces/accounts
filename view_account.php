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

// Actions on the Unreconciled tab (planned payment paid; transaction matched by hand to a statement line; marked paid by mistake).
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
$planRows = $dueRows = $unrecRows = [];
if( !( $gContent instanceof AccountsPaypal ) ) {
	$cur = $gContent->getCurrentBalance( $gBitUser->getUserTimezone() );
	$running = $cur['amount'];
	$tz = $gBitUser->getUserTimezone();
	$split = $gContent->getDueAndComing( ( new \DateTime( 'today', $tz ) )->modify( '+84 days' )->getTimestamp(), $tz );
	$money = fn( $a ) => [ 'out' => bccomp( $a, '0', 2 ) < 0 ? number_format( (float)ltrim( $a, '-' ), 2 ) : '', 'in' => bccomp( $a, '0', 2 ) > 0 ? number_format( (float)$a, 2 ) : '' ];
	foreach( $split['coming'] as $o ) {
		$running = bcadd( $running, $o['amount'], 2 );
		$planRows[] = [ 'date' => ( new \DateTime( '@'.$o['when'] ) )->setTimezone( $tz )->format( 'D j M Y' ), 'description' => $o['description'], 'xref_id' => $o['xref_id'], 'movable' => $o['movable'],
			'balance' => number_format( (float)$running, 2 ) ] + $money( $o['amount'] );
	}
	// Due on or before the day the balance is held at, not yet confirmed paid: they wait here, not on the front page, until you say they were paid.
	foreach( $split['due'] as $o ) {
		$dueRows[] = [ 'date' => ( new \DateTime( '@'.$o['when'] ) )->setTimezone( $tz )->format( 'D j M Y' ), 'description' => $o['description'], 'xref_id' => $o['xref_id'], 'via' => $o['via'] ] + $money( $o['amount'] );
	}
	// Marked paid, waiting for the statement line. Each offers the statement lines it could be, same amount first, for the odd one the import cannot pair.
	$matched = $gContent->matchedLineIds();
	foreach( $gContent->getUnreconciled() as $u ) {
		$cands = [];
		foreach( $all as $l ) {
			$days = AccountsReconcile::daysBetween( $u['date'], $l['epoch'] );
			if( !isset( $matched[$l['xref_id']] ) && $days >= -AccountsReconcile::DAYS_BEFORE && $days <= 30 ) {
				$cands[] = [ 'xref_id' => $l['xref_id'], 'exact' => bccomp( $l['amount'], $u['amount'], 2 ) === 0, 'label' => $l['date'].'  '.$l['desc'].'  '.number_format( (float)$l['amount'], 2 ) ];
			}
		}
		usort( $cands, fn( $a, $b ) => (int)$b['exact'] <=> (int)$a['exact'] );
		$unrecRows[] = [ 'xref_id' => $u['xref_id'], 'date' => ( new \DateTime( '@'.$u['date'] ) )->setTimezone( $tz )->format( 'D j M Y' ), 'description' => $u['description'],
			'cands' => array_slice( $cands, 0, 25 ) ] + $money( $u['amount'] );
	}
	$gBitSmarty->assign( 'planNow', number_format( (float)$cur['amount'], 2 ) );
}
$gBitSmarty->assign( 'planRows',  $planRows );
$gBitSmarty->assign( 'dueRows',   $dueRows );
$gBitSmarty->assign( 'unrecRows', $unrecRows );
$gBitSmarty->assign( 'gContent',   $gContent );
$gBitSmarty->assign( 'contactLink', $gContent->getContactLink() );
$gBitSmarty->assign( 'canUpdate',  $gBitUser->hasPermission( 'p_accounts_update' ) );
$gBitSmarty->assign( 'canPlan',    !( $gContent instanceof AccountsPaypal ) && $gBitUser->hasPermission( 'p_accounts_update' ) );
$gBitSmarty->assign( 'canImport',  $gContent::GUID === AccountsAccount::GUID && $gBitUser->hasPermission( 'p_accounts_create' ) );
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
$gBitSmarty->assign( 'ty',         $ty );
$gBitSmarty->assign( 'opening',    $opening ? number_format( (float)$opening['amount'], 2 ) : null );
$gBitSmarty->assign( 'closing',    $all ? $fmt( end( $all )['balance'] ) : '' );

$gBitSystem->display( 'bitpackage:accounts/view_account.tpl', KernelTools::tra( 'Account' ).': '.$gContent->getTitle() );
