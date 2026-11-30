<?php
/**
 * Matching transactions marked paid (AccountsAccount::getUnreconciled()) to the statement lines that arrive later, so an
 * import can tie them off by itself and only the odd one needs a person. The rule is deliberately plain: the same amount,
 * the statement line dated from a few days before to a week or so after the day the item was paid, one line per item, the
 * closest date first. Anything that does not pair up is left alone, never guessed at.
 *
 * @package accounts
 */
namespace Bitweaver\Accounts;

class AccountsReconcile {

	/** How many days before the paid date a statement line may be dated, and how many after. */
	const DAYS_BEFORE = 3;
	const DAYS_AFTER  = 10;

	/** Whole days from one date to another (epochs for midnight in the same zone; rounding absorbs a clock change). */
	public static function daysBetween( int $pFrom, int $pTo ): int {
		return (int)round( ( $pTo - $pFrom ) / 86400 );
	}

	/**
	 * Pair unreconciled transactions with statement lines.
	 *
	 * @param  array<int,array> $pUnrec    AccountsAccount::getUnreconciled() rows
	 * @param  array<int,array> $pLines    candidate lines: 'epoch', 'amount' and the field named by $pKeyField
	 * @param  string           $pKeyField the field that identifies a line ('key' for lines read from a file, 'xref_id' for stored ones)
	 * @param  bool             $pOpposite match an amount to its negative (money in on one side, out on the other: a PayPal deposit and the bank line that paid it)
	 * @param  int              $pBefore   days before the row's date a line may be dated
	 * @param  int              $pAfter    days after
	 * @return array<int,array{unrec:int,line:string|int,days:int}>  one entry per pair, the unreconciled row's xref_id and the line's key
	 */
	public static function match( array $pUnrec, array $pLines, string $pKeyField = 'key', bool $pOpposite = false, int $pBefore = self::DAYS_BEFORE, int $pAfter = self::DAYS_AFTER ): array {
		$pairs = [];
		foreach( $pUnrec as $u ) {
			foreach( $pLines as $i => $l ) {
				if( bccomp( $u['amount'], $pOpposite ? bcmul( $l['amount'], '-1', 2 ) : $l['amount'], 2 ) !== 0 ) {
					continue;
				}
				$days = self::daysBetween( $u['date'], $l['epoch'] );
				if( $days >= -$pBefore && $days <= $pAfter ) {
					$pairs[] = [ 'unrec' => $u['xref_id'], 'line' => $l[$pKeyField], 'days' => $days, 'order' => $i, 'u' => $u['date'] ];
				}
			}
		}
		// the closest dates first, then the oldest paid item, then the earlier line, so a tie is settled the same way every time
		usort( $pairs, fn( $a, $b ) => abs( $a['days'] ) <=> abs( $b['days'] ) ?: $a['u'] <=> $b['u'] ?: $a['order'] <=> $b['order'] );
		$usedUnrec = $usedLine = $out = [];
		foreach( $pairs as $p ) {
			if( isset( $usedUnrec[$p['unrec']] ) || isset( $usedLine[$p['line']] ) ) {
				continue;
			}
			$usedUnrec[$p['unrec']] = $usedLine[$p['line']] = true;
			$out[] = [ 'unrec' => $p['unrec'], 'line' => $p['line'], 'days' => $p['days'] ];
		}
		return $out;
	}

	/**
	 * Where a noted balance and a statement's printed balance fall on the same day, whether they agree. The bank prints a
	 * balance only on the last line of a day, and a balance noted by hand is read off the bank's app, so a difference is a
	 * flag to look at (a payment that cleared after the note), not an error.
	 *
	 * @param  array<int,array> $pLines  statement lines with 'date' (Y-m-d), 'epoch' and 'balance' (null when not printed)
	 * @param  array<int,array> $pNoted  AccountsAccount::getNotedBalances()
	 * @return array<int,array{date:string,noted:string,printed:string,diff:string}>  newest day first, at most $pLimit
	 */
	public static function compareNoted( array $pLines, array $pNoted, \DateTimeZone $pTz, int $pLimit = 8 ): array {
		$printed = [];
		foreach( $pLines as $l ) {
			if( $l['balance'] !== null ) {
				$printed[$l['date']] = $l['balance'];   // the last line of a day carries the day's closing balance
			}
		}
		$out = [];
		foreach( $pNoted as $n ) {
			$day = ( new \DateTime( '@'.$n['at'] ) )->setTimezone( $pTz )->format( 'Y-m-d' );
			if( isset( $printed[$day] ) && !isset( $out[$day] ) ) {
				$out[$day] = [ 'date' => $day, 'noted' => $n['amount'], 'printed' => $printed[$day], 'diff' => bcsub( $n['amount'], $printed[$day], 2 ) ];
			}
		}
		krsort( $out );
		return array_slice( array_values( $out ), 0, $pLimit );
	}
}
