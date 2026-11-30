<?php
/**
 * Cross-references a PayPal account's ledger with the bank accounts. PayPal moves money in from a bank or card (a funding line) and back
 * out to one (a payout line); each of those is also a line on a bank account, worded with PayPal's name. This pairs them: the same amount,
 * opposite sign, the bank line dated from a day before to ten days after the PayPal line, one bank line each, the closest date first.
 * Both sides keep a note of the other (the PayPal line's `bank_line` / `bank_account`, the bank line's `paypal_line` / `payee`), so a pair
 * made by hand and one made here look the same and a later run never touches them.
 *
 * The payee is read from PayPal's own references: a funding line carries the reference of the payment or refund it paid for, and that
 * row carries the other party's name. That is the real payee behind a bank line that only says PayPal.
 *
 * @package accounts
 */
namespace Bitweaver\Accounts;

class AccountsPaypalLink {

	/** The bank line may be dated this many days before the PayPal line, and this many after (card refunds are slow). */
	const DAYS_BEFORE = 1;
	const DAYS_AFTER  = 10;

	/**
	 * Every live ledger line of a PayPal account, oldest first.
	 *
	 * @return array<int,array>  xref_id, item, date (epoch), amount (net, signed), data (decoded)
	 */
	public static function paypalLines( AccountsAccount $pPaypal ): array {
		$rs = $pPaypal->mDb->query(
			"SELECT `xref_id`, `item`, `start_date`, `xkey`, `data` FROM `".BIT_DB_PREFIX."liberty_xref`
				WHERE `content_id` = ? AND `item` NOT IN (".AccountsAccount::NOT_LINES.") AND `end_date` IS NULL ORDER BY `start_date`, `xorder`, `xref_id`",
			[ (int)$pPaypal->mContentId ]
		);
		$ret = [];
		while( $r = $rs->fetchRow() ) {
			$ret[] = [ 'xref_id' => (int)$r['xref_id'], 'item' => $r['item'], 'date' => (int)$r['start_date'], 'amount' => bcadd( (string)$r['xkey'], '0', 2 ),
				'data' => !empty( $r['data'] ) ? ( json_decode( $r['data'], true ) ?: [] ) : [] ];
		}
		return $ret;
	}

	/**
	 * Bank lines that mention PayPal in their own wording, on every bank account. 'linked' says whether a PayPal line has been paired with it.
	 *
	 * @return array<int,array>  xref_id, account_id, account (title), epoch, amount, desc, linked
	 */
	public static function bankLines(): array {
		global $gBitDb;
		$rows = $gBitDb->getAll(
			"SELECT x.`xref_id`, x.`content_id`, x.`start_date`, x.`xkey`, x.`data`, lc.`title`
				FROM `".BIT_DB_PREFIX."liberty_xref` x INNER JOIN `".BIT_DB_PREFIX."liberty_content` lc ON lc.`content_id` = x.`content_id`
				WHERE lc.`content_type_guid` = ? AND x.`item` NOT IN (".AccountsAccount::NOT_LINES.") AND x.`end_date` IS NULL AND UPPER( x.`data` ) LIKE '%PAYPAL%'
				ORDER BY x.`start_date`, x.`xref_id`",
			[ AccountsAccount::GUID ]
		) ?: [];
		$ret = [];
		foreach( $rows as $r ) {
			$d = !empty( $r['data'] ) ? ( json_decode( $r['data'], true ) ?: [] ) : [];
			$ret[] = [ 'xref_id' => (int)$r['xref_id'], 'account_id' => (int)$r['content_id'], 'account' => (string)$r['title'], 'epoch' => (int)$r['start_date'],
				'amount' => bcadd( (string)$r['xkey'], '0', 2 ), 'desc' => (string)( $d['description'] ?? '' ), 'linked' => !empty( $d['paypal_line'] ) ];
		}
		return $ret;
	}

	/** The PayPal lines that move money to or from a bank or card and have not been paired with a bank line. */
	public static function unlinkedPaypal( array $pLines ): array {
		return array_values( array_filter( $pLines, fn( $l ) => in_array( $l['item'], [ 'PP_FUND', 'PP_PAYOUT' ], true ) && empty( $l['data']['bank_line'] ) ) );
	}

	/** Who a funding or payout line was for, from the payment or refund its reference points at; '' when PayPal gives none. */
	public static function payee( array $pLine, array $pByTxn ): string {
		$target = $pByTxn[(string)( $pLine['data']['ref'] ?? '' )] ?? null;
		if( !$target || empty( $target['data']['name'] ) ) {
			return '';
		}
		$name = (string)$target['data']['name'];
		return $target['item'] === 'PP_REFUND' ? ( bccomp( $target['amount'], '0', 2 ) < 0 ? 'refund to ' : 'refund from ' ).$name : $name;
	}

	/** Pair one PayPal line with one bank line, noting it on both sides. */
	public static function link( AccountsAccount $pPaypal, array $pLine, array $pBank, array $pByTxn ): bool {
		$bankAccount = AccountsAccount::loadFor( $pBank['account_id'] );
		$bankAccount->load();
		$payee = self::payee( $pLine, $pByTxn );
		return $pPaypal->setLineData( $pLine['xref_id'], [ 'bank_line' => $pBank['xref_id'], 'bank_account' => $pBank['account_id'] ] )
			&& $bankAccount->setLineData( $pBank['xref_id'], [ 'paypal_line' => $pLine['xref_id'], 'payee' => $payee !== '' ? $payee : null ] );
	}

	/**
	 * Pair every unpaired PayPal funding and payout line, on every PayPal account, with the unpaired bank lines that mention PayPal.
	 *
	 * @return array{linked:int,paypal_left:int,bank_left:int}
	 */
	public static function run(): array {
		global $gBitDb;
		$bank = array_values( array_filter( self::bankLines(), fn( $b ) => !$b['linked'] ) );
		$linked = $left = 0;
		foreach( $gBitDb->getCol( "SELECT `content_id` FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_type_guid` = ?", [ AccountsPaypal::GUID ] ) ?: [] as $id ) {
			$pp = AccountsAccount::loadFor( (int)$id );
			$pp->load();
			$lines = self::paypalLines( $pp );
			$byTxn = $byId = [];
			foreach( $lines as $l ) {
				$byId[$l['xref_id']] = $l;
				if( !empty( $l['data']['txn'] ) ) {
					$byTxn[(string)$l['data']['txn']] = $l;
				}
			}
			$todo = self::unlinkedPaypal( $lines );
			$byBank = array_column( $bank, null, 'xref_id' );
			$used = [];
			foreach( AccountsReconcile::match( array_map( fn( $l ) => [ 'xref_id' => $l['xref_id'], 'date' => $l['date'], 'amount' => $l['amount'] ], $todo ), $bank, 'xref_id', true, self::DAYS_BEFORE, self::DAYS_AFTER ) as $m ) {
				if( self::link( $pp, $byId[$m['unrec']], $byBank[$m['line']], $byTxn ) ) {
					$linked++;
					$used[$m['line']] = true;
				}
			}
			$bank = array_values( array_filter( $bank, fn( $b ) => !isset( $used[$b['xref_id']] ) ) );
			$left += count( $todo ) - count( $used );
		}
		return [ 'linked' => $linked, 'paypal_left' => $left, 'bank_left' => count( $bank ) ];
	}
}
