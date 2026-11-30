<?php
/**
 * Statement import for a bank account. The bank is the master record, so every statement line becomes
 * one xref row on the account, its item the bank's own Type code (see DEVELOPER.md). Importing is safe to
 * repeat: each line carries an import key (hash of date, amount, type, description and its n-th
 * occurrence in the file), and a key already on the account is skipped, so overlapping statements and a
 * second run of the same file add nothing.
 *
 * @package accounts
 */
namespace Bitweaver\Accounts;

use Bitweaver\Liberty\LibertyXref;

class AccountsImport {

	/** The bank's Type codes that have an item of their own; ')))' is contactless. Anything else goes to BANK_OTHER. */
	const TYPE_ITEMS = [
		'DD' => 'DD', 'BP' => 'BP', 'CR' => 'CR', 'VIS' => 'VIS', ')))' => 'CTL',
		'DR' => 'DR', 'TFR' => 'TFR', 'ATM' => 'ATM', 'OBP' => 'OBP',
	];

	/**
	 * Parse one bank "Date,Type,Description,Paid Out,Paid In,Balance" CSV.
	 *
	 * @param  string        $pCsv     file contents
	 * @param  string        $pSource  file name, kept on each line as its source
	 * @param  \DateTimeZone $pTz      the zone a statement date is midnight in
	 * @return array{lines:array,errors:array}
	 */
	public static function parseBankCsv( string $pCsv, string $pSource, \DateTimeZone $pTz ): array {
		$lines = $errors = [];
		$seen = [];
		$handle = fopen( 'php://memory', 'r+' );
		fwrite( $handle, preg_replace( '/^\xEF\xBB\xBF/', '', $pCsv ) );
		rewind( $handle );
		$rowNo = 0;
		while( ( $row = fgetcsv( $handle, 0, ',', '"', '' ) ) !== false ) {
			$rowNo++;
			if( $row === [ null ] || count( $row ) < 5 ) {
				continue;
			}
			if( $rowNo === 1 && strcasecmp( trim( $row[0] ), 'Date' ) === 0 ) {
				continue;
			}
			$date = \DateTime::createFromFormat( '!d M Y', trim( $row[0] ), $pTz );
			$out  = self::money( $row[3] ?? '' );
			$in   = self::money( $row[4] ?? '' );
			if( !$date || ( $out === null && $in === null ) ) {
				$errors[] = "$pSource line $rowNo: not a statement line";
				continue;
			}
			$type   = trim( $row[1] );
			$amount = bcsub( $in ?? '0', $out ?? '0', 2 );
			$desc   = trim( $row[2] );
			$iso    = $date->format( 'Y-m-d' );
			$base   = $iso.'|'.$amount.'|'.$type.'|'.$desc;
			$seen[$base] = ( $seen[$base] ?? 0 ) + 1;
			$balance = self::money( $row[5] ?? '' );
			$lines[] = [
				'date'    => $iso,
				'epoch'   => $date->getTimestamp(),
				'type'    => $type,
				'item'    => self::TYPE_ITEMS[$type] ?? 'BANK_OTHER',
				'desc'    => $desc,
				'amount'  => $amount,
				'balance' => $balance,
				'key'     => 'h'.substr( sha1( $base.'|'.$seen[$base] ), 0, 24 ),
				'source'  => $pSource,
			];
		}
		fclose( $handle );

		return [ 'lines' => $lines, 'errors' => $errors ];
	}

	/** PayPal descriptions that are a payment in or out, by lower-case name: money in is a sale, money out a payment made. */
	const PAYPAL_PAYMENTS = [
		'website payment', 'express checkout payment', 'mobile payment', 'subscription payment', 'invoice payment',
		'pre-approved payment bill user payment', 'payment received', 'billpay transaction', 'payment sent',
	];

	/** PayPal descriptions for money moved in from a bank or card to fund a payment. */
	const PAYPAL_FUNDING = [ 'bank deposit to pp account', 'bank deposit to paypal account', 'general card deposit', 'general credit card deposit' ];

	/** PayPal descriptions for money moved back out to a bank or card. */
	const PAYPAL_PAYOUTS = [ 'general card withdrawal', 'general credit card withdrawal', 'user initiated withdrawal', 'withdraw funds to bank account' ];

	/** Holds, reversals and the like: kept as PP_OTHER so the balance still adds up. */
	const PAYPAL_OTHER = [ 'account hold for open authorisation', 'reversal of general account hold', 'general currency conversion', 'invoice received' ];

	/** The line item for a PayPal row: its description and the sign of its gross decide, never the amount alone. Null for an unknown description. */
	public static function paypalItem( string $pDescription, string $pGross ): ?string {
		$d = strtolower( trim( $pDescription ) );
		return match( true ) {
			in_array( $d, self::PAYPAL_FUNDING, true ) => 'PP_FUND',
			in_array( $d, self::PAYPAL_PAYOUTS, true )  => 'PP_PAYOUT',
			$d === 'payment refund'                     => 'PP_REFUND',
			in_array( $d, self::PAYPAL_PAYMENTS, true ) => bccomp( $pGross, '0', 2 ) > 0 ? 'PP_SALE' : 'PP_BUY',
			in_array( $d, self::PAYPAL_OTHER, true )    => 'PP_OTHER',
			default                                     => null,
		};
	}

	/**
	 * Parse a PayPal activity CSV (the "CSR" activity download, or the older Download layout) into a ledger line for every row that moves
	 * PayPal's balance. The line's amount is the net; gross, fee, the other party's name, PayPal's transaction id and the reference
	 * transaction id it carries (which links a funding deposit to the payment or refund it paid for) are kept in the row's data, and PayPal's
	 * printed balance after the row goes in 'balance' so checkBalances() can show a missing row. Rows with no effect on the balance
	 * (authorisations of nothing) and rows PayPal did not complete are counted, not stored. A description not known is filed as PP_OTHER
	 * and counted in 'check' so a new kind of row is looked at, not lost.
	 *
	 * @return array{lines:array,errors:array,skipped:array<string,int>,check:array<string,int>}
	 */
	public static function parsePaypalCsv( string $pCsv, string $pSource, \DateTimeZone $pTz ): array {
		$lines = $errors = $skipped = $check = $seen = [];
		$handle = fopen( 'php://memory', 'r+' );
		fwrite( $handle, preg_replace( '/^\xEF\xBB\xBF/', '', $pCsv ) );
		rewind( $handle );
		$head = fgetcsv( $handle, 0, ',', '"', '' );
		$col = [];
		foreach( (array)$head as $i => $name ) {
			$col[strtolower( trim( (string)$name ) )] = $i;
		}
		$typeCol = $col['description'] ?? $col['type'] ?? null;
		if( $typeCol === null || !isset( $col['gross'], $col['net'], $col['transaction id'], $col['date'] ) ) {
			fclose( $handle );
			return [ 'lines' => [], 'errors' => [ "$pSource: not a PayPal activity file (no Date, Description, Gross, Net and Transaction ID columns)" ], 'skipped' => [], 'check' => [] ];
		}
		$get = fn( array $r, string $k ) => isset( $col[$k] ) ? trim( (string)( $r[$col[$k]] ?? '' ) ) : '';
		$rowNo = 1;
		while( ( $r = fgetcsv( $handle, 0, ',', '"', '' ) ) !== false ) {
			$rowNo++;
			if( $r === [ null ] || count( $r ) < 5 ) {
				continue;
			}
			$type   = trim( (string)$r[$typeCol] );
			$gross  = self::money( $get( $r, 'gross' ) );
			$fee    = self::money( $get( $r, 'fee' ) ) ?? '0.00';
			$net    = self::money( $get( $r, 'net' ) );
			$status = $get( $r, 'status' );
			$cur    = strtoupper( $get( $r, 'currency' ) );
			$txn    = $get( $r, 'transaction id' );
			$date   = \DateTime::createFromFormat( '!d/m/Y', $get( $r, 'date' ), $pTz ) ?: \DateTime::createFromFormat( '!d M Y', $get( $r, 'date' ), $pTz );
			if( !$date || $gross === null || $net === null || $txn === '' ) {
				$errors[] = "$pSource line $rowNo: not a usable PayPal row";
				continue;
			}
			if( $cur !== '' && $cur !== 'GBP' ) {
				$errors[] = "$pSource line $rowNo: $cur row skipped (only GBP is handled)";
				continue;
			}
			if( $status !== '' && strcasecmp( $status, 'Completed' ) !== 0 ) {
				$skipped[$type.' ('.$status.')'] = ( $skipped[$type.' ('.$status.')'] ?? 0 ) + 1;
				continue;
			}
			if( bccomp( $net, '0', 2 ) === 0 && bccomp( $gross, '0', 2 ) === 0 ) {
				$skipped[$type.' (no money moved)'] = ( $skipped[$type.' (no money moved)'] ?? 0 ) + 1;
				continue;
			}
			$item = self::paypalItem( $type, $gross );
			if( $item === null ) {
				$item = 'PP_OTHER';
				$check[$type] = ( $check[$type] ?? 0 ) + 1;
			}
			$name = $get( $r, 'name' );
			$seen[$txn] = ( $seen[$txn] ?? 0 ) + 1;
			$lines[] = [
				'date'    => $date->format( 'Y-m-d' ),
				'epoch'   => $date->getTimestamp(),
				'type'    => $type,
				'item'    => $item,
				'desc'    => $type.( $name !== '' ? ' - '.$name : '' ).( bccomp( $fee, '0', 2 ) !== 0 ? ' (gross '.$gross.', fee '.ltrim( $fee, '-' ).')' : '' ),
				'amount'  => $net,
				'balance' => self::money( $get( $r, 'balance' ) ),
				'key'     => 'p'.substr( sha1( $txn.'|'.$seen[$txn] ), 0, 24 ),
				'source'  => $pSource,
				'extra'   => array_filter( [
					'gross' => $gross, 'fee' => bccomp( $fee, '0', 2 ) !== 0 ? $fee : null, 'net' => $net, 'txn' => $txn,
					'ref' => $get( $r, 'reference txn id' ), 'name' => $name,
					'postage' => ( $post = self::money( $get( $r, 'postage and packaging amount' ) ) ) !== null && bccomp( $post, '0', 2 ) !== 0 ? $post : null,
				], fn( $v ) => $v !== null && $v !== '' ),
			];
		}
		fclose( $handle );
		ksort( $skipped );
		return [ 'lines' => $lines, 'errors' => $errors, 'skipped' => $skipped, 'check' => $check ];
	}

	/** A bank amount as a plain decimal string, or null when blank. */
	private static function money( string $pValue ): ?string {
		$v = str_replace( [ ',', ' ', '£' ], '', trim( $pValue ) );
		return $v === '' || !is_numeric( $v ) ? null : bcadd( $v, '0', 2 );
	}

	/**
	 * Where the printed balances disagree with the lines. The bank prints a balance only on the last line of
	 * a day; between two printed balances the lines in between must add up to the difference.
	 *
	 * @return string[]  one message per disagreement; empty when the file reconciles
	 */
	public static function checkBalances( array $pLines ): array {
		$problems = [];
		$prev = null;
		$sum = '0';
		foreach( $pLines as $l ) {
			$sum = bcadd( $sum, $l['amount'], 2 );
			if( $l['balance'] !== null ) {
				if( $prev !== null && bccomp( bcadd( $prev, $sum, 2 ), $l['balance'], 2 ) !== 0 ) {
					$problems[] = $l['source'].' '.$l['date'].': balance '.$l['balance'].' but the lines give '.bcadd( $prev, $sum, 2 );
				}
				$prev = $l['balance'];
				$sum = '0';
			}
		}
		return $problems;
	}

	/**
	 * The balance before the first line, worked back from the first balance the bank printed: that balance
	 * less everything from the first line up to and including the line carrying it. Only meaningful for the
	 * earliest statement of an account, so the caller uses it only when the account has no lines yet.
	 */
	public static function deriveOpening( array $pLines ): ?string {
		$sum = '0';
		foreach( $pLines as $l ) {
			$sum = bcadd( $sum, $l['amount'], 2 );
			if( $l['balance'] !== null ) {
				return bcsub( $l['balance'], $sum, 2 );
			}
		}
		return null;
	}

	/**
	 * Mark each line as new or already held, by import key, against what the account already has.
	 * Duplicate keys within the batch itself (the same statement given twice) count as already held.
	 */
	public static function classify( AccountsAccount $pAccount, array $pLines ): array {
		$have = [];
		$rs = $pAccount->mDb->query(
			"SELECT `xkey_ext` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` NOT IN (".AccountsAccount::NOT_LINES.") AND `xkey_ext` IS NOT NULL",
			[ (int)$pAccount->mContentId ]
		);
		while( $r = $rs->fetchRow() ) {
			$have[(string)$r['xkey_ext']] = true;
		}
		foreach( $pLines as &$l ) {
			$l['new'] = !isset( $have[$l['key']] );
			$have[$l['key']] = true;
		}
		return $pLines;
	}

	/**
	 * Store the new lines on the account. Each is its own row; one failing is counted and reported, the rest still go in.
	 *
	 * @return array{added:int,failed:int,linked:int,errors:string[],ids:array<string,int>,paypal:?array}  ids = the new row's xref_id by import key; paypal = AccountsPaypalLink::run()
	 */
	public static function store( AccountsAccount $pAccount, array $pLines ): array {
		$added = $failed = 0;
		$errors = $ids = [];
		$order = (int)$pAccount->mDb->getOne(
			"SELECT MAX(`xorder`) FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ?",
			[ (int)$pAccount->mContentId ]
		);
		foreach( $pLines as $l ) {
			if( empty( $l['new'] ) ) {
				continue;
			}
			$data = [ 'description' => $l['desc'], 'source' => $l['source'] ];
			if( $l['item'] === 'BANK_OTHER' ) {
				$data['code'] = $l['type'];
			}
			// a source-specific detail a line carries (a PayPal sale's gross, fee, net and transaction id)
			$data = array_merge( $data, (array)( $l['extra'] ?? [] ) );
			if( $l['balance'] !== null ) {
				$data['balance'] = $l['balance'];
			}
			$xref = new LibertyXref();
			$xref->mContentTypeGuid = $pAccount->mContentTypeGuid;
			$xref->mPackageGuid     = $pAccount->mPackageGuid;
			// store() takes the hash by reference - a named variable, never a literal.
			$hash = [
				'content_id' => (int)$pAccount->mContentId,
				'item'       => $l['item'],
				'xorder'     => ++$order,
				'start_date' => $l['epoch'],
				'xkey'       => $l['amount'],
				'xkey_ext'   => $l['key'],
				'edit'       => json_encode( $data ),
			];
			if( $xref->store( $hash ) ) {
				$added++;
				$ids[$l['key']] = (int)$xref->mXrefId;
			} else {
				$failed++;
				$errors = array_merge( $errors, array_map( 'strval', $xref->mErrors ) );
			}
		}
		// Link the new lines to suppliers the contacts' statement text already recognises.
		// New PayPal or bank lines may complete a pair: tie PayPal's funding and payouts to the bank lines that carried them. First, so the
		// payee PayPal names is on the bank line when the supplier rules run.
		$paypal = $added ? AccountsPaypalLink::run() : null;
		$linked = $added ? AccountsSupplier::fill( (int)$pAccount->mContentId ) : 0;
		if( $paypal && $paypal['linked'] ) {
			$linked += AccountsSupplier::fill();   // the bank lines just paired may be on another account
		}
		return [ 'added' => $added, 'failed' => $failed, 'linked' => $linked, 'errors' => array_values( array_unique( $errors ) ), 'ids' => $ids, 'paypal' => $paypal ];
	}
}
