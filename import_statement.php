<?php
/**
 * Import bank statement CSVs onto a bank account: upload, preview (what is new, what is already held,
 * whether the printed balances reconcile), then import. Repeating an import adds nothing.
 *
 * @package accounts
 */

namespace Bitweaver\Accounts;

use Bitweaver\KernelTools;

require_once '../kernel/includes/setup_inc.php';

global $gBitSystem, $gBitSmarty, $gBitUser;

$gBitSystem->verifyPackage( 'accounts' );
$gBitSystem->verifyPermission( 'p_accounts_create' );

$gContent = AccountsAccount::loadFor( (int)( $_REQUEST['content_id'] ?? 0 ) );
$gContent->load();
if( !$gContent->isValid() ) {
	$gBitSystem->fatalError( KernelTools::tra( 'No valid account specified.' ) );
}
if( $gContent::GUID !== AccountsAccount::GUID && $gContent::GUID !== AccountsPaypal::GUID ) {
	$gBitSystem->fatalError( KernelTools::tra( 'Statement import here is for bank and PayPal accounts.' ) );
}
$isPaypal = $gContent instanceof AccountsPaypal;   // a PayPal activity file: only the sales are kept, see AccountsImport::parsePaypalCsv()

$tz = $gBitUser->getUserTimezone();
$files = [];   // name => csv text, from this upload or carried over from the preview
$pdfs = [];    // names of uploaded PDFs, waiting in pending/ until the import is confirmed
$errors = [];
$accountKey = (int)$gContent->mContentId;
$pendingDir = ACCOUNTS_IMPORT_PATH.'pending/'.$accountKey.'/';
$safeName = fn( $n ) => preg_replace( '/[^A-Za-z0-9 ()._-]/', '_', basename( (string)$n ) );

if( !empty( $_FILES['csv']['name'] ) && is_array( $_FILES['csv']['name'] ) ) {
	foreach( $_FILES['csv']['name'] as $i => $name ) {
		if( $_FILES['csv']['error'][$i] === UPLOAD_ERR_OK && is_uploaded_file( $_FILES['csv']['tmp_name'][$i] ) ) {
			if( preg_match( '/\.pdf$/i', $name ) ) {
				// A personal-account PDF is read into the same CSV text the business download gives; the PDF itself
				// waits in pending/ and is archived once the import is confirmed.
				$read = AccountsPdfStatement::toCsv( $_FILES['csv']['tmp_name'][$i] );
				foreach( $read['warnings'] as $w ) {
					$errors[] = basename( $name ).': '.$w;
				}
				if( $read['csv'] !== '' ) {
					$files[basename( $name )] = $read['csv'];
					if( !is_dir( $pendingDir ) ) {
						mkdir( $pendingDir, 0777, true );
					}
					if( move_uploaded_file( $_FILES['csv']['tmp_name'][$i], $pendingDir.$safeName( $name ) ) ) {
						$pdfs[] = basename( $name );
					}
				}
			} else {
				$files[basename( $name )] = (string)file_get_contents( $_FILES['csv']['tmp_name'][$i] );
			}
		} elseif( $_FILES['csv']['error'][$i] !== UPLOAD_ERR_NO_FILE ) {
			$errors[] = basename( $name ).': upload failed';
		}
	}
} elseif( !empty( $_POST['carry_name'] ) && is_array( $_POST['carry_name'] ) ) {
	foreach( $_POST['carry_name'] as $i => $name ) {
		$files[(string)$name] = (string)( $_POST['carry_csv'][$i] ?? '' );
	}
	foreach( (array)( $_POST['carry_pdf'] ?? [] ) as $name ) {
		if( isset( $files[(string)$name] ) ) {
			$pdfs[] = (string)$name;
		}
	}
}
ksort( $files );

$lines = [];
$problems = [];
$skipped = $unrecognised = [];
foreach( $files as $name => $text ) {
	$parsed = $isPaypal ? AccountsImport::parsePaypalCsv( $text, $name, $tz ) : AccountsImport::parseBankCsv( $text, $name, $tz );
	$errors = array_merge( $errors, $parsed['errors'] );
	$problems = array_merge( $problems, AccountsImport::checkBalances( $parsed['lines'] ) );   // PayPal prints a balance on every row, so a missing row shows
	if( $isPaypal ) {
		foreach( $parsed['skipped'] as $t => $n ) {
			$skipped[$t] = ( $skipped[$t] ?? 0 ) + $n;
		}
		foreach( $parsed['check'] as $t => $n ) {
			$unrecognised[$t] = ( $unrecognised[$t] ?? 0 ) + $n;
		}
	}
	$lines = array_merge( $lines, $parsed['lines'] );
}
// A line type that is not registered for this kind of account cannot be stored (the lines would be dropped); say so before anything is read in.
if( $lines ) {
	$known = $gContent->mDb->getCol( "SELECT `item` FROM `".BIT_DB_PREFIX."liberty_xref_item` WHERE `content_type_guid` = ?", [ $gContent->mContentTypeGuid ] ) ?: [];
	$missing = array_values( array_diff( array_unique( array_column( $lines, 'item' ) ), $known ) );
	if( $missing ) {
		$errors[] = 'Line types not set up on this site yet: '.implode( ', ', $missing ).'. Apply the accounts Local Scheme in the Liberty admin (Local Scheme page), then import again. Nothing has been imported.';
		$lines = [];
	}
}
$lines = $lines ? AccountsImport::classify( $gContent, $lines ) : [];
$newCount = count( array_filter( $lines, fn( $l ) => $l['new'] ) );

// Is this statement for this account? The number it names against the one recorded on the account (refused on a
// mismatch), and whether it follows on from the account's balance (a warning needing a tick). PayPal has no bank number.
$bankDetails = $isPaypal ? [ 'sortcode' => null, 'number' => null ] : $gContent->getBankDetails();
$numberChecks = [];     // file => [ found sort code / number, result ]
$numberBlocked = false;
$offerDetails = null;   // the first number found while the account has none recorded
if( !$isPaypal ) {
	foreach( $files as $name => $text ) {
		$found = AccountsStatementCheck::identify( $name, in_array( $name, $pdfs, true ) ? $pendingDir.$safeName( $name ) : null );
		$cmp = AccountsStatementCheck::compareNumber( $found, $bankDetails );
		$numberBlocked = $numberBlocked || $cmp === 'mismatch';
		if( $found !== null && $bankDetails['number'] === null && $offerDetails === null ) {
			$offerDetails = $found;
		}
		$numberChecks[] = [ 'file' => $name, 'found' => $found, 'result' => $cmp,
			'sortcode' => $found ? AccountsStatementCheck::formatSortCode( (string)$found['sortcode'] ) : '' ];
	}
}
$continuity = null;
if( !$isPaypal && $newCount ) {
	$opening = $gContent->getOpening();
	$continuity = AccountsStatementCheck::continuity( $lines, $gContent->getStatementLines( $tz ), $opening ? bcadd( (string)$opening['amount'], '0', 2 ) : null );
}
$gap = $continuity !== null && !$continuity['ok'];

// Transactions marked paid and not yet on a statement: pair them with the new lines (same amount, close date) so the import
// can tie them off; what does not pair is left for the account's Unreconciled tab.
$unrec = $gContent->getUnreconciled();
$matches = $unrec && $lines ? AccountsReconcile::match( $unrec, array_values( array_filter( $lines, fn( $l ) => $l['new'] ) ), 'key' ) : [];
$unrecById = array_column( $unrec, null, 'xref_id' );
$lineByKey = array_column( $lines, null, 'key' );
$matchView = $matchedLine = [];
foreach( $matches as $m ) {
	$matchedLine[$m['line']] = $unrecById[$m['unrec']]['description'];
	$matchView[] = [ 'paid' => ( new \DateTime( '@'.$unrecById[$m['unrec']]['date'] ) )->setTimezone( $tz )->format( 'Y-m-d' ), 'what' => $unrecById[$m['unrec']]['description'],
		'date' => $lineByKey[$m['line']]['date'], 'desc' => $lineByKey[$m['line']]['desc'], 'amount' => $lineByKey[$m['line']]['amount'], 'days' => $m['days'] ];
}
$stillUnmatched = count( $unrec ) - count( $matches );
$noteCheck = $lines ? AccountsReconcile::compareNoted( $lines, $gContent->getNotedBalances(), $tz ) : [];

$result = null;
$refused = false;
if( !empty( $_POST['do_import'] ) && $lines ) {
	// Enforced here as well as in the preview, which can be bypassed: a number that names another account is never imported,
	// and a statement that does not follow on needs the tick.
	if( $numberBlocked ) {
		$errors[] = KernelTools::tra( 'Nothing was imported: a statement names a different account from this one.' );
		$refused = true;
	} elseif( $gap && empty( $_POST['confirm_gap'] ) ) {
		$errors[] = KernelTools::tra( 'Nothing was imported: the statement does not follow on from this account\'s balance. Tick the box to import it anyway.' );
		$refused = true;
	}
}
if( !empty( $_POST['do_import'] ) && $lines && !$refused ) {
	if( !empty( $_POST['save_details'] ) && $offerDetails !== null && $bankDetails['number'] === null ) {
		$gContent->setBankDetails( $offerDetails['sortcode'], $offerDetails['number'] );
	}
	// A first import into an account with no opening balance sets one, worked back from the first printed balance.
	$hasLines = (bool)$gContent->mDb->getOne( "SELECT COUNT(*) FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` NOT IN (".AccountsAccount::NOT_LINES.")", [ (int)$gContent->mContentId ] );
	$openingSet = null;
	if( !$isPaypal && !$hasLines && !$gContent->getOpening() && ( $derived = AccountsImport::deriveOpening( $lines ) ) !== null && $gContent->storeOpening( $derived ) ) {
		$openingSet = $derived;
	}
	$result = AccountsImport::store( $gContent, $lines );
	// The raw files are kept, as health keeps its uploads: archive/<account content_id>/<name>.
	$archiveDir = ACCOUNTS_IMPORT_PATH.'archive/'.(int)$gContent->mContentId.'/';
	if( !is_dir( $archiveDir ) ) {
		mkdir( $archiveDir, 0777, true );
	}
	foreach( $files as $name => $text ) {
		$safe = $safeName( $name );
		if( $safe === '' || $safe[0] === '.' ) {
			continue;
		}
		if( in_array( $name, $pdfs, true ) && is_file( $pendingDir.$safe ) ) {
			rename( $pendingDir.$safe, $archiveDir.$safe );   // the original PDF
			$safe = preg_replace( '/\.pdf$/i', '', $safe ).'.csv';   // and the text read from it, beside it
		}
		file_put_contents( $archiveDir.$safe, $text );
	}
	$result['reconciled'] = 0;
	foreach( $matches as $m ) {
		if( !empty( $result['ids'][$m['line']] ) && $gContent->endUnreconciled( (int)$m['unrec'], (int)$result['ids'][$m['line']] ) ) {
			$result['reconciled']++;
		}
	}
	$result['opening'] = $openingSet;
	$errors = array_merge( $errors, $result['errors'] );
	$lines = $files = [];
}

$archived = [];
foreach( glob( ACCOUNTS_IMPORT_PATH.'archive/'.(int)$gContent->mContentId.'/*.{csv,pdf}', GLOB_BRACE ) ?: [] as $path ) {
	$archived[] = [ 'name' => basename( $path ), 'size' => filesize( $path ), 'mtime' => filemtime( $path ) ];
}
usort( $archived, fn( $a, $b ) => strcmp( $b['name'], $a['name'] ) );

$otherTypes = array_unique( array_map( fn( $l ) => $l['type'], array_filter( $lines, fn( $l ) => $l['item'] === 'BANK_OTHER' ) ) );

$gBitSmarty->assign( 'gContent',   $gContent );
$gBitSmarty->assign( 'files',      $files );
$gBitSmarty->assign( 'pdfs',       $pdfs );
$gBitSmarty->assign( 'lines',      $lines );
$gBitSmarty->assign( 'newCount',   $newCount );
$gBitSmarty->assign( 'isPaypal',   $isPaypal );
$gBitSmarty->assign( 'itemCounts', array_count_values( array_column( array_filter( $lines, fn( $l ) => $l['new'] ), 'item' ) ) );
$gBitSmarty->assign( 'skipped',    $skipped );
$gBitSmarty->assign( 'unrecognised', $unrecognised );
$gBitSmarty->assign( 'matchView',  $matchView );
$gBitSmarty->assign( 'matchedLine', $matchedLine );
$gBitSmarty->assign( 'stillUnmatched', $stillUnmatched );
$gBitSmarty->assign( 'noteCheck',  $noteCheck );
$gBitSmarty->assign( 'problems',   $problems );
$gBitSmarty->assign( 'numberChecks',  $numberChecks );
$gBitSmarty->assign( 'numberBlocked', $numberBlocked );
$gBitSmarty->assign( 'offerDetails',  $offerDetails ? $offerDetails + [ 'sortcode_text' => AccountsStatementCheck::formatSortCode( (string)$offerDetails['sortcode'] ) ] : null );
$gBitSmarty->assign( 'continuity',    $continuity );
$gBitSmarty->assign( 'gap',           $gap );
$gBitSmarty->assign( 'bankSortText',  AccountsStatementCheck::formatSortCode( (string)$bankDetails['sortcode'] ) );
$gBitSmarty->assign( 'bankNumber',    $bankDetails['number'] );
$gBitSmarty->assign( 'otherTypes', $otherTypes );
$gBitSmarty->assign( 'archived',   $archived );
$gBitSmarty->assign( 'result',     $result );
$gBitSmarty->assign( 'errors',     $errors );

$gBitSystem->display( 'bitpackage:accounts/import_statement.tpl', KernelTools::tra( 'Import statements' ).': '.$gContent->getTitle() );
