<?php
/**
 * Sanity checks on a statement before it is imported, so one for another account is caught at the preview:
 *
 *  - the bank account number (and sort code) the statement says it belongs to, read from the PDF text or from the
 *    file name, against the number held on the account;
 *  - continuity: the balance the statement implies just before its first new line against the balance the account
 *    holds on the day before.
 *
 * Plain functions on plain arrays (no database), so they can be tried on their own. The UK forms: sort code
 * six digits (shown 12-34-56), account number eight.
 *
 * @package accounts
 */
namespace Bitweaver\Accounts;

class AccountsStatementCheck {

	/** Six digits of a sort code, however typed (12-34-56, 123456, 12 34 56), or null. */
	public static function normaliseSortCode( string $p ): ?string {
		$d = preg_replace( '/\D/', '', $p );
		return strlen( $d ) === 6 ? $d : null;
	}

	/** Eight digits of an account number, or null. */
	public static function normaliseNumber( string $p ): ?string {
		$d = preg_replace( '/\D/', '', $p );
		return strlen( $d ) === 8 ? $d : null;
	}

	public static function formatSortCode( string $p ): string {
		return strlen( $p ) === 6 ? substr( $p, 0, 2 ).'-'.substr( $p, 2, 2 ).'-'.substr( $p, 4, 2 ) : $p;
	}

	/**
	 * The account a statement file says it is for.
	 *
	 * @param  string      $pName     the file's name
	 * @param  string|null $pPdfPath  the PDF itself, when it is one: its text is read first, since it always prints both numbers
	 * @return array{sortcode:?string,number:string,from:string}|null  'from' is 'pdf' or 'name'
	 */
	public static function identify( string $pName, ?string $pPdfPath ): ?array {
		if( $pPdfPath !== null && is_file( $pPdfPath ) && ( $text = self::pdfText( $pPdfPath ) ) !== null && ( $found = self::fromText( $text ) ) !== null ) {
			return $found + [ 'from' => 'pdf' ];
		}
		return ( $found = self::fromName( $pName ) ) !== null ? $found + [ 'from' => 'name' ] : null;
	}

	/**
	 * From statement text: the sort code and number printed together ("12-34-56   87654321"). A statement also lists
	 * other accounts in its lines, but only as an unbroken six digits, so the dashed pair is the account's own; the
	 * pair that appears most often wins (it is in every page header).
	 *
	 * @return array{sortcode:string,number:string}|null
	 */
	public static function fromText( string $pText ): ?array {
		if( !preg_match_all( '/(?<!\d)(\d{2})-(\d{2})-(\d{2})\s+(\d{8})(?!\d)/', $pText, $m, PREG_SET_ORDER ) ) {
			return null;
		}
		$count = [];
		foreach( $m as $x ) {
			$k = $x[1].$x[2].$x[3].'|'.$x[4];
			$count[$k] = ( $count[$k] ?? 0 ) + 1;
		}
		arsort( $count );
		[ $sort, $num ] = explode( '|', (string)array_key_first( $count ) );
		return [ 'sortcode' => $sort, 'number' => $num ];
	}

	/**
	 * From a file name: an eight-digit run that is not a date (20261105_12345678.csv carries both), taking the sort code
	 * if one is written beside it (05 November - 12-34-56 _ 12345678.pdf).
	 *
	 * @return array{sortcode:?string,number:string}|null
	 */
	public static function fromName( string $pName ): ?array {
		$base = pathinfo( $pName, PATHINFO_FILENAME );
		$sort = null;
		if( preg_match( '/(?<!\d)(\d{2})-(\d{2})-(\d{2})(?!\d)/', $base, $m ) ) {
			$sort = $m[1].$m[2].$m[3];
		}
		preg_match_all( '/(?<!\d)\d{8}(?!\d)/', $base, $all );
		foreach( $all[0] as $cand ) {
			if( !self::looksLikeDate( $cand ) ) {
				return [ 'sortcode' => $sort, 'number' => $cand ];
			}
		}
		return null;
	}

	private static function looksLikeDate( string $p ): bool {
		$y = (int)substr( $p, 0, 4 );
		return $y >= 1990 && $y <= 2100 && checkdate( (int)substr( $p, 4, 2 ), (int)substr( $p, 6, 2 ), $y );
	}

	private static function pdfText( string $pPath ): ?string {
		$out = @shell_exec( 'pdftotext -layout '.escapeshellarg( $pPath ).' - 2>/dev/null' );
		return is_string( $out ) && $out !== '' ? $out : null;
	}

	/**
	 * Does what a file says match the account? 'ok', 'mismatch' or 'unchecked' (the account has no number recorded, or
	 * the file names none). A sort code is only compared when both sides have one.
	 *
	 * @param  array{sortcode:?string,number:string}|null $pFound
	 * @param  array{sortcode:?string,number:?string}     $pAccount
	 */
	public static function compareNumber( ?array $pFound, array $pAccount ): string {
		if( $pFound === null || $pAccount['number'] === null ) {
			return 'unchecked';
		}
		if( $pFound['number'] !== $pAccount['number'] ) {
			return 'mismatch';
		}
		if( $pFound['sortcode'] !== null && $pAccount['sortcode'] !== null && $pFound['sortcode'] !== $pAccount['sortcode'] ) {
			return 'mismatch';
		}
		return 'ok';
	}

	/**
	 * The balance the statement implies just before its first new line's day: the first balance the bank printed on or
	 * after that day, less every line from that day up to and including the line carrying it.
	 *
	 * @param  array<int,array> $pLines  statement lines in file order, each with date (Y-m-d), amount, balance (or null) and new
	 * @return array{date:string,balance:string}|null  null when nothing is new or no balance is printed from that day on
	 */
	public static function impliedBefore( array $pLines ): ?array {
		$day = null;
		foreach( $pLines as $l ) {
			if( !empty( $l['new'] ) && ( $day === null || $l['date'] < $day ) ) {
				$day = $l['date'];
			}
		}
		if( $day === null ) {
			return null;
		}
		$sum = '0';
		$started = false;
		foreach( $pLines as $l ) {
			$started = $started || $l['date'] >= $day;
			if( !$started ) {
				continue;
			}
			$sum = bcadd( $sum, $l['amount'], 2 );
			if( $l['balance'] !== null ) {
				return [ 'date' => $day, 'balance' => bcsub( $l['balance'], $sum, 2 ) ];
			}
		}
		return null;
	}

	/**
	 * Does the statement follow on from the account? Compares impliedBefore() with the account's balance before that day.
	 *
	 * @param  array<int,array> $pLines
	 * @param  array<int,array> $pAccountLines  the account's stored lines in order: date (Y-m-d) and running balance
	 * @param  string|null      $pOpening       the account's opening balance, or null when none is set
	 * @return array{ok:bool,date:string,statement:string,account:string}|null  null when it cannot be told (no printed balance, or the account has neither lines nor an opening balance)
	 */
	public static function continuity( array $pLines, array $pAccountLines, ?string $pOpening ): ?array {
		$implied = self::impliedBefore( $pLines );
		if( $implied === null ) {
			return null;
		}
		$account = null;
		foreach( $pAccountLines as $l ) {
			if( $l['date'] < $implied['date'] ) {
				$account = $l['balance'];
			} else {
				break;
			}
		}
		$account ??= $pOpening;
		if( $account === null || ( !$pAccountLines && $pOpening === null ) ) {
			return null;
		}
		return [ 'ok' => bccomp( $account, $implied['balance'], 2 ) === 0, 'date' => $implied['date'], 'statement' => $implied['balance'], 'account' => bcadd( $account, '0', 2 ) ];
	}
}
