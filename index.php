<?php
/**
 * Accounts — the list of accounts, each linking to its transactions.
 *
 * @package accounts
 * @subpackage functions
 */

namespace Bitweaver\Accounts;

use Bitweaver\KernelTools;

require_once '../kernel/includes/setup_inc.php';

global $gBitSystem, $gBitSmarty, $gBitUser, $gBitDb;

$gBitSystem->verifyPackage( 'accounts' );
$gBitSystem->verifyPermission( 'p_accounts_view' );

// Balances noted by hand (the bank's app is the only live source between statements).
if( !empty( $_POST['note_balance'] ) && $gBitUser->hasPermission( 'p_accounts_update' ) ) {
	foreach( (array)( $_POST['balance'] ?? [] ) as $id => $val ) {
		$val = str_replace( [ ',', '£', ' ' ], '', trim( (string)$val ) );
		if( $val !== '' && is_numeric( $val ) ) {
			$noted = AccountsAccount::loadFor( (int)$id );
			$noted->load();
			if( $noted->isValid() && !( $noted instanceof AccountsPaypal ) ) {
				$noted->storeBalanceNote( $val );
			}
		}
	}
	header( 'Location: '.ACCOUNTS_PKG_URL.'index.php' );
	die;
}

// A planned payment has been paid: it becomes a transaction awaiting its statement line, and the planned line rolls on.
if( !empty( $_POST['mark_paid'] ) && $gBitUser->hasPermission( 'p_accounts_update' ) ) {
	$paidOn = AccountsAccount::loadFor( (int)( $_POST['account_id'] ?? 0 ) );
	$paidOn->load();
	if( $paidOn->isValid() && !( $paidOn instanceof AccountsPaypal ) ) {
		$paidOn->markPaid( (int)$_POST['mark_paid'], $gBitUser->getUserTimezone() );
	}
	header( 'Location: '.ACCOUNTS_PKG_URL.'index.php'.( !empty( $_POST['days'] ) ? '?days='.(int)$_POST['days'] : '' ) );
	die;
}

$accounts = $gBitDb->getAll(
	"SELECT lc.`content_id`, lc.`title`, lc.`content_type_guid`,
			( SELECT COUNT(*) FROM `".BIT_DB_PREFIX."liberty_xref` x
				WHERE x.`content_id` = lc.`content_id` AND x.`item` NOT IN (".AccountsAccount::NOT_LINES.") AND x.`end_date` IS NULL ) AS txn_count,
			( SELECT FIRST 1 c.`title` FROM `".BIT_DB_PREFIX."liberty_xref` l
				JOIN `".BIT_DB_PREFIX."liberty_content` c ON ( c.`content_id` = l.`xref` )
				WHERE l.`content_id` = lc.`content_id` AND l.`item` = 'CONTACT' AND l.`end_date` IS NULL ) AS contact_title
		FROM `".BIT_DB_PREFIX."liberty_content` lc
		WHERE lc.`content_type_guid` IN ( ?, ?, ? )
		ORDER BY lc.`title`",
	[ AccountsAccount::GUID, AccountsPaypal::GUID, AccountsRent::GUID ]
);

// The next month: every planned line still to come in the window across the bank accounts, a repeating line once per occurrence,
// with the combined balance carried on from the balance each account is held at. That balance already includes its own day, so an
// account's list starts the day after it; planned lines dated on or before that day are not here but on the account's Unreconciled
// tab, to be marked paid by hand (see AccountsAccount::getDueAndComing()).
$tz = $gBitUser->getUserTimezone();
$days = max( 7, min( 120, (int)( $_REQUEST['days'] ?? 28 ) ) );
$to   = ( new \DateTime( 'today', $tz ) )->modify( '+'.$days.' days' )->getTimestamp();   // exclusive: 28 days is four weeks
$forecast = [];
$counts = [];   // account content_id => [ due (planned, not yet marked paid), awaiting (marked paid, not on a statement) ]
$balances = [];
$startBalance = '0';
$cashStart = [];    // cash account content_id => its balance now, raw
$cashCols = [];     // the cash accounts, one balance column each in the forecast
$hasPlan = false;
foreach( $accounts as $a ) {
	if( $a['content_type_guid'] === AccountsPaypal::GUID ) {
		continue;
	}
	$acct = AccountsAccount::loadFor( (int)$a['content_id'] );
	$acct->load();
	$cur = $acct->getCurrentBalance( $tz );
	$isCash = $acct->isCash();
	if( $isCash ) {
		$startBalance = bcadd( $startBalance, $cur['amount'], 2 );
		$cashStart[(int)$a['content_id']] = $cur['amount'];
		$cashCols[] = [ 'account_id' => (int)$a['content_id'], 'title' => $a['title'] ];
	}
	$balances[] = [ 'cash' => $isCash, 'account_id' => (int)$a['content_id'], 'title' => $a['title'], 'amount' => number_format( (float)$cur['amount'], 2 ),
		'as_at' => $cur['as_at'] ? ( new \DateTime( '@'.$cur['as_at'] ) )->setTimezone( $tz )->format( 'j M' ) : '', 'source' => $cur['source'] ];
	if( $isCash ) {
		$split = $acct->getDueAndComing( $to, $tz );
		$counts[(int)$a['content_id']] = [ 'due' => count( $split['due'] ), 'awaiting' => count( $acct->getUnreconciled() ) ];
		foreach( $split['coming'] as $o ) {
			$hasPlan = true;
			$forecast[] = $o + [ 'account' => $a['title'], 'account_id' => (int)$a['content_id'] ];
		}
	}
}
usort( $forecast, fn( $x, $y ) => $x['when'] <=> $y['when'] ?: $x['xref_id'] <=> $y['xref_id'] );
$running = $startBalance;
$each = $cashStart;   // each account's own running balance, so moving money between accounts can be seen coming
foreach( $forecast as &$f ) {
	$running = bcadd( $running, $f['amount'], 2 );
	$each[$f['account_id']] = bcadd( $each[$f['account_id']], $f['amount'], 2 );
	$f['bal'] = [];
	foreach( $each as $id => $v ) {
		$f['bal'][$id] = [ 'v' => number_format( (float)$v, 2 ), 'neg' => bccomp( $v, '0', 2 ) < 0 ];
	}
	$f['date']    = ( new \DateTime( '@'.$f['when'] ) )->setTimezone( $tz )->format( 'D j M' );
	$f['out']     = bccomp( $f['amount'], '0', 2 ) < 0 ? number_format( (float)ltrim( $f['amount'], '-' ), 2 ) : '';
	$f['in']      = bccomp( $f['amount'], '0', 2 ) > 0 ? number_format( (float)$f['amount'], 2 ) : '';
	$f['balance'] = number_format( (float)$running, 2 );
	$f['negTotal'] = bccomp( $running, '0', 2 ) < 0;
}
unset( $f );
$totalOut = $totalIn = '0';
foreach( $forecast as $f ) {
	if( bccomp( $f['amount'], '0', 2 ) < 0 ) {
		$totalOut = bcadd( $totalOut, ltrim( $f['amount'], '-' ), 2 );
	} else {
		$totalIn = bcadd( $totalIn, $f['amount'], 2 );
	}
}
$gBitSmarty->assign( 'totalOut', number_format( (float)$totalOut, 2 ) );
$gBitSmarty->assign( 'totalIn',  number_format( (float)$totalIn, 2 ) );
$gBitSmarty->assign( 'spare',    number_format( (float)bcsub( $totalIn, $totalOut, 2 ), 2 ) );
$gBitSmarty->assign( 'balances', $balances );
$gBitSmarty->assign( 'cashCols', $cashCols );
$gBitSmarty->assign( 'spanFoot',  count( $cashCols ) + 2 );    // the columns after Paid in, in the Total row
$gBitSmarty->assign( 'spanSpare', count( $cashCols ) + 6 );    // the label of the Spare row
$gBitSmarty->assign( 'opening',  array_column( array_filter( $balances, fn( $b ) => $b['cash'] ), null, 'account_id' ) );
$gBitSmarty->assign( 'canNote',  $gBitUser->hasPermission( 'p_accounts_update' ) );

$gBitSmarty->assign( 'forecast',     $forecast );
$gBitSmarty->assign( 'hasPlan',      $hasPlan );
$gBitSmarty->assign( 'days',         $days );
$gBitSmarty->assign( 'startBalance', number_format( (float)$startBalance, 2 ) );
$gBitSmarty->assign( 'accounts', $accounts );
$gBitSmarty->assign( 'counts',   $counts );
$gBitSmarty->assign( 'canCreate', $gBitUser->hasPermission( 'p_accounts_create' ) );

$gBitSystem->display( 'bitpackage:accounts/list_accounts.tpl', KernelTools::tra( 'Accounts' ) );
