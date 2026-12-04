<?php
/**
 * One account (a bank account, a payment-service account, a rent account...) — the base
 * object every statement-line xref row hangs off. Stored as a pure liberty_content record
 * (content_type_guid='accountsaccount'), title = the account's own name; content_id is the only
 * identifier. The Contact record for the bank or service holding the account is linked to it
 * with a CONTACT xref row and supplies the extra detail (sort code, number, addresses) — see
 * this package's DEVELOPER.md.
 *
 * @package accounts
 */
namespace Bitweaver\Accounts;

use Bitweaver\Liberty\LibertyContent;

defined( 'ACCOUNTSACCOUNT_CONTENT_TYPE_GUID' ) || define( 'ACCOUNTSACCOUNT_CONTENT_TYPE_GUID', 'accountsaccount' );

#[\AllowDynamicProperties]
class AccountsAccount extends LibertyContent {

	/** Content type of this class; a subclass (AccountsPaypal, AccountsRent) overrides these three. */
	const GUID        = 'accountsaccount';
	const NAME        = 'Account';
	const NAME_PLURAL = 'Accounts';

	/** Row items that are not statement lines (the quoted list for a NOT IN): the contact link, opening balance, planned lines, noted balances and unreconciled transactions. */
	const NOT_LINES = "'CONTACT','OPENING','PLAN','BALANCE','UNREC'";

	/**
	 * The right class for a stored account, whichever kind it is (bank or PayPal).
	 *
	 * @param int|null $pContentId  Null for a blank account of the base kind.
	 */
	public static function loadFor( $pContentId ): AccountsAccount {
		global $gBitDb;
		$guid = $pContentId ? $gBitDb->getOne( "SELECT `content_type_guid` FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_id` = ?", [ (int)$pContentId ] ) : null;
		$class = [ AccountsPaypal::GUID => AccountsPaypal::class, AccountsRent::GUID => AccountsRent::class ][(string)$guid] ?? AccountsAccount::class;
		return new $class( null, (int)$pContentId );
	}

	/**
	 * @param int|null $pDummy      Unused — LibertyBase::getNewObject() always calls
	 *                              `new $class(null, $contentId)`; see HealthDay for the same contract.
	 * @param int|null $pContentId  liberty_content.content_id to load.
	 */
	public function __construct( $pDummy = null, $pContentId = null ) {
		parent::__construct();
		$this->mContentTypeGuid = static::GUID;
		$this->mContentId = (int)( $pContentId ?? $pDummy );

		$this->registerContentType(
			static::GUID, [
				'content_type_guid'   => static::GUID,
				'content_name'        => static::NAME,
				'content_name_plural' => static::NAME_PLURAL,
				'handler_class'       => ( new \ReflectionClass( static::class ) )->getShortName(),
				'handler_package'     => 'accounts',
				'handler_file'        => ( new \ReflectionClass( static::class ) )->getShortName().'.php',
				'maintainer_url'      => 'https://www.bitweaver.org',
		], );

		$this->mViewContentPerm    = 'p_accounts_view';
		$this->mCreateContentPerm  = 'p_accounts_create';
		$this->mUpdateContentPerm  = 'p_accounts_update';
		$this->mAdminContentPerm   = 'p_accounts_admin';
		$this->mExpungeContentPerm = 'p_accounts_expunge';
	}

	/**
	 * @param  array $pLookupHash  Must contain 'content_id'.
	 * @return static|null
	 */
	public static function lookup( $pLookupHash ) {
		$ret = null;
		$lookupContentId = null;
		if( !empty( $pLookupHash['content_id'] ) && is_numeric( $pLookupHash['content_id'] ) ) {
			$lookupContentId = (int)$pLookupHash['content_id'];
		}
		if( static::verifyId( $lookupContentId ) ) {
			$ret = static::getLibertyObject( $lookupContentId, static::GUID );
		}
		return $ret;
	}

	/**
	 * Load the account into $this->mInfo from liberty_content.
	 *
	 * @return int|null  Row count (> 0) on success, or null if mContentId is not set.
	 */
	public function load() {
		if( $this->verifyId( $this->mContentId ) ) {
			$selectSql = $joinSql = $whereSql = '';
			$bindVars = [];

			$whereSql = " WHERE lc.`content_id` = ? AND lc.`content_type_guid` = ?";
			$bindVars[] = $this->mContentId;
			$bindVars[] = static::GUID;

			$this->getServicesSql( 'content_load_sql_function', $selectSql, $joinSql, $whereSql, $bindVars, $this );

			$sql = "SELECT lc.* $selectSql
						, uue.`login` AS `modifier_user`, uue.`real_name` AS `modifier_real_name`
						, uuc.`login` AS `creator_user`, uuc.`real_name` AS `creator_real_name`
					FROM `".BIT_DB_PREFIX."liberty_content` lc
						LEFT JOIN `".BIT_DB_PREFIX."users_users` uue ON (uue.`user_id` = lc.`modifier_user_id`)
						LEFT JOIN `".BIT_DB_PREFIX."users_users` uuc ON (uuc.`user_id` = lc.`user_id`) $joinSql
					$whereSql";
			if( $this->mInfo = $this->mDb->getRow( $sql, $bindVars ) ) {
				$this->mContentId       = $this->mInfo['content_id'];
				$this->mContentTypeGuid = $this->mInfo['content_type_guid'];
				$this->mInfo['creator'] = $this->mInfo['creator_real_name'] ?? $this->mInfo['creator_user'];
				$this->mInfo['editor']  = $this->mInfo['modifier_real_name'] ?? $this->mInfo['modifier_user'];
				LibertyContent::load();
			}
			return count( $this->mInfo );
		}
		return null;
	}

	/**
	 * @param  array $pParamHash
	 * @return bool
	 */
	public function verifyAccountData( array &$pParamHash ): bool {
		$pParamHash['title'] = trim( (string)( $pParamHash['title'] ?? '' ) );
		if( $pParamHash['title'] === '' ) {
			$this->mErrors['title'] = 'The account needs a name.';
		}
		return count( $this->mErrors ) == 0;
	}

	/**
	 * @param  array $pParamHash  Data to persist; modified in place.
	 * @return bool
	 */
	public function store( array &$pParamHash ): bool {
		if( $this->verifyAccountData( $pParamHash ) ) {
			$this->StartTrans();
			if( LibertyContent::store( $pParamHash ) ) {
				$this->mContentId          = $pParamHash['content_id'];
				$this->mInfo['content_id'] = $this->mContentId;
				$this->CompleteTrans();
			} else {
				$this->mDb->RollbackTrans();
			}
		}
		return count( $this->mErrors ) == 0;
	}

	/**
	 * @return bool TRUE when mContentId refers to a real row of this content type.
	 */
	public function isValid() {
		if( !@$this->verifyId( $this->mContentId ) ) {
			return false;
		}
		return (bool)$this->mDb->getOne(
			"SELECT 1 FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_id` = ? AND `content_type_guid` = ?",
			[ $this->mContentId, static::GUID ]
		);
	}

	/**
	 * The CONTACT link's xref row, or null — one per account.
	 */
	public function getContactLink(): ?array {
		if( !$this->isValid() ) {
			return null;
		}
		$row = $this->mDb->getRow(
			"SELECT FIRST 1 x.`xref_id`, x.`xref`, c.`title` AS `contact_title`
				FROM `".BIT_DB_PREFIX."liberty_xref` x
					LEFT JOIN `".BIT_DB_PREFIX."liberty_content` c ON ( c.`content_id` = x.`xref` )
				WHERE x.`content_id` = ? AND x.`item` = 'CONTACT' AND x.`end_date` IS NULL
				ORDER BY x.`xref_id` DESC",
			[ (int)$this->mContentId ]
		);
		return $row ?: null;
	}

	/**
	 * The opening balance row (xkey = amount), or null when none is set.
	 */
	public function getOpening(): ?array {
		return $this->mDb->getRow(
			"SELECT FIRST 1 `xref_id`, `xkey` AS `amount` FROM `".BIT_DB_PREFIX."liberty_xref`
				WHERE `content_id` = ? AND `item` = 'OPENING' AND `end_date` IS NULL ORDER BY `xref_id` DESC",
			[ (int)$this->mContentId ]
		) ?: null;
	}

	/**
	 * Set (or change) the opening balance. $pAmount is a plain decimal string.
	 */
	public function storeOpening( string $pAmount ): bool {
		$old = $this->getOpening();
		$hash = [ 'content_id' => (int)$this->mContentId, 'item' => 'OPENING', 'xkey' => bcadd( $pAmount, '0', 2 ) ];
		if( $old ) {
			$hash['xref_id'] = (int)$old['xref_id'];
		}
		return $this->storeRow( $hash );
	}

	/**
	 * Store one xref row on this account through a LibertyXref scoped to it (loading it first when it has an xref_id).
	 */
	protected function storeRow( array $pHash ): bool {
		$xref = new \Bitweaver\Liberty\LibertyXref();
		$xref->mContentTypeGuid = $this->mContentTypeGuid;
		$xref->mPackageGuid     = $this->mPackageGuid;
		if( !empty( $pHash['xref_id'] ) ) {
			$xref->load( (int)$pHash['xref_id'] );
		}
		return $xref->store( $pHash );
	}

	/**
	 * The live planned lines on this account.
	 *
	 * @return array<int,array>  xref_id, due (epoch), amount (signed string), description, repeat, until, via, note
	 */
	public function getPlanned(): array {
		$rs = $this->mDb->query(
			"SELECT `xref_id`, `start_date`, `xkey`, `xkey_ext`, `data` FROM `".BIT_DB_PREFIX."liberty_xref`
				WHERE `content_id` = ? AND `item` = 'PLAN' AND `end_date` IS NULL ORDER BY `start_date`, `xref_id`",
			[ (int)$this->mContentId ]
		);
		$ret = [];
		while( $r = $rs->fetchRow() ) {
			$data = !empty( $r['data'] ) ? ( json_decode( $r['data'], true ) ?: [] ) : [];
			$ret[] = [
				'xref_id'     => (int)$r['xref_id'],
				'due'         => (int)$r['start_date'],
				'amount'      => bcadd( (string)$r['xkey'], '0', 2 ),
				'description' => (string)$r['xkey_ext'],
				'repeat'      => (string)( $data['repeat'] ?? '' ),
				'until'       => (string)( $data['until'] ?? '' ),
				'via'         => (string)( $data['via'] ?? '' ),
				'day'         => (int)( $data['day'] ?? 0 ),
				'adjust'      => (string)( $data['adjust'] ?? '' ),
				'note'        => (string)( $data['note'] ?? '' ),
			];
		}
		return $ret;
	}

	/**
	 * Add or change a planned line. $pLine: due (epoch), amount, description, repeat, until, via, note; xref_id to change one.
	 */
	public function storePlanned( array $pLine ): bool {
		$hash = [
			'content_id' => (int)$this->mContentId,
			'item'       => 'PLAN',
			'start_date' => (int)$pLine['due'],
			'xkey'       => bcadd( (string)$pLine['amount'], '0', 2 ),
			'xkey_ext'   => (string)$pLine['description'],
			'edit'       => json_encode( array_filter( [
				'repeat' => $pLine['repeat'] ?? '', 'until' => $pLine['until'] ?? '', 'via' => $pLine['via'] ?? '', 'note' => $pLine['note'] ?? '',
				// 'prev' / 'next': pay on the working day before / after when the date is a weekend or bank holiday
				'adjust' => in_array( $pLine['adjust'] ?? '', [ 'prev', 'next' ], true ) ? $pLine['adjust'] : '',
				// a monthly line remembers its day of the month, so the 31st survives a short month
				'day' => isset( AccountsPlan::MONTH_STEPS[$pLine['repeat'] ?? ''] ) ? (int)date( 'j', (int)$pLine['due'] ) : '',
			], fn( $v ) => $v !== '' ) ?: new \stdClass() ),
		];
		if( !empty( $pLine['xref_id'] ) ) {
			$hash['xref_id'] = (int)$pLine['xref_id'];
		} else {
			$hash['xorder'] = 1 + (int)$this->mDb->getOne( "SELECT MAX(`xorder`) FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ?", [ (int)$this->mContentId ] );
		}
		return $this->storeRow( $hash );
	}

	/**
	 * The bank's own identifiers for this account, kept on the account (a contact is the bank, not the account, and a
	 * person can hold several accounts at one bank): sort code as six digits and account number as eight, or null.
	 *
	 * @return array{sortcode:?string,number:?string}
	 */
	public function getBankDetails(): array {
		return [ 'sortcode' => $this->getPreference( 'accounts_sortcode' ) ?: null, 'number' => $this->getPreference( 'accounts_number' ) ?: null ];
	}

	/** Record the sort code and account number (already normalised by AccountsStatementCheck); null clears one. */
	public function setBankDetails( ?string $pSortCode, ?string $pNumber ): void {
		$this->storePreference( 'accounts_sortcode', $pSortCode );
		$this->storePreference( 'accounts_number', $pNumber );
	}

	/** Whether the account's balance is cash in hand (counted in the front-page forecast). A tenancy ledger, say, is not. Default yes. */
	public function isCash(): bool {
		return $this->getPreference( 'accounts_cash', $this instanceof AccountsRent ? 'n' : 'y' ) !== 'n';
	}

	public function setCash( bool $pCash ): void {
		$this->storePreference( 'accounts_cash', $pCash ? null : 'n' );
	}

	/** Note the balance as it stands now (or at $pAt, an epoch), e.g. read off the bank's app. */
	public function storeBalanceNote( string $pAmount, ?int $pAt = null ): bool {
		return $this->storeRow( [
			'content_id' => (int)$this->mContentId, 'item' => 'BALANCE', 'start_date' => $pAt ?? time(),
			'xkey' => bcadd( $pAmount, '0', 2 ),
			'xorder' => 1 + (int)$this->mDb->getOne( "SELECT MAX(`xorder`) FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ?", [ (int)$this->mContentId ] ),
		] );
	}

	/**
	 * The best current balance: the latest of the last statement line (its date) and the latest balance noted by hand.
	 *
	 * @return array{amount:string,as_at:?int,source:string}  source is 'statement', 'noted' or 'opening'
	 */
	public function getCurrentBalance( \DateTimeZone $pTz ): array {
		$lines = $this->getStatementLines( $pTz );
		$last = $lines ? end( $lines ) : null;
		$opening = $this->getOpening();
		$cur = $last
			? [ 'amount' => $last['balance'], 'as_at' => ( new \DateTime( $last['date'], $pTz ) )->getTimestamp(), 'source' => 'statement' ]
			: [ 'amount' => $opening ? bcadd( (string)$opening['amount'], '0', 2 ) : '0.00', 'as_at' => null, 'source' => 'opening' ];
		$note = $this->mDb->getRow(
			"SELECT FIRST 1 `start_date`, `xkey` FROM `".BIT_DB_PREFIX."liberty_xref`
				WHERE `content_id` = ? AND `item` = 'BALANCE' AND `end_date` IS NULL ORDER BY `start_date` DESC, `xref_id` DESC",
			[ (int)$this->mContentId ]
		);
		if( $note && ( $cur['as_at'] === null || (int)$note['start_date'] >= $cur['as_at'] ) ) {
			$cur = [ 'amount' => bcadd( (string)$note['xkey'], '0', 2 ), 'as_at' => (int)$note['start_date'], 'source' => 'noted' ];
		}
		return $cur;
	}

	/** Take a planned line off the forecast, keeping the row (end-dated), not deleting it. */
	public function archivePlanned( int $pXrefId ): bool {
		return $this->storeRow( [ 'xref_id' => $pXrefId, 'content_id' => (int)$this->mContentId, 'item' => 'PLAN', 'end_date' => time() ] );
	}

	/**
	 * A planned line has happened: a repeating one moves to its next due date after $pAfter (or is archived once past
	 * its until date), a one-off is archived. The row is kept, not deleted, so the forecast history stays.
	 */
	public function completePlanned( int $pXrefId, \DateTimeZone $pTz ): bool {
		foreach( $this->getPlanned() as $p ) {
			if( $p['xref_id'] !== $pXrefId ) {
				continue;
			}
			$next = $p['repeat'] !== '' ? AccountsPlan::nextDue( $p['due'], $p['repeat'], $pTz, $p['day'] ) : null;
			if( $next !== null && $p['until'] !== '' ) {
				$until = \DateTime::createFromFormat( '!Y-m-d', $p['until'], $pTz );
				if( $until && $next > $until->getTimestamp() ) {
					$next = null;
				}
			}
			return $next !== null
				? $this->storeRow( [ 'xref_id' => $pXrefId, 'content_id' => (int)$this->mContentId, 'item' => 'PLAN', 'start_date' => $next ] )
				: $this->archivePlanned( $pXrefId );
		}
		return false;
	}

	/** The next free xorder on this account, for a row added after the existing ones. */
	protected function nextOrder(): int {
		return 1 + (int)$this->mDb->getOne( "SELECT MAX(`xorder`) FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ?", [ (int)$this->mContentId ] );
	}

	/**
	 * Every planned occurrence not yet dealt with, oldest first, up to $pTo: those from each line's current due date,
	 * however long ago that was, and those to come. Nothing drops off by date or because a balance has been noted; a line
	 * only moves on when someone marks it paid, done or removed. 'overdue' flags one dated today or earlier.
	 * A planned line is a rolling template: only the occurrence at its current due date can be marked paid, shown as 'movable'.
	 *
	 * @return array<int,array>  AccountsPlan::occurrences() rows plus 'movable'
	 */
	public function getUnpaid( int $pTo, \DateTimeZone $pTz ): array {
		$tomorrow = ( new \DateTime( 'tomorrow', $pTz ) )->getTimestamp();
		$ret = [];
		foreach( AccountsPlan::occurrences( $this->getPlanned(), 0, $pTo, $pTz ) as $o ) {
			$o['movable'] = $o['nominal'] === $o['due'];
			$o['overdue'] = $o['when'] < $tomorrow;
			$ret[] = $o;
		}
		return $ret;
	}

	/**
	 * Transactions marked paid but not yet seen on a statement (item UNREC): date paid (epoch), signed amount, what it was, the
	 * planned line it came from. They are real transactions on the account, kept out of the statement view and its running
	 * balance, which stay as the bank prints them. They end when a statement line is matched to them.
	 *
	 * @return array<int,array>  xref_id, date, amount, description, plan, via, note
	 */
	public function getUnreconciled(): array {
		$rs = $this->mDb->query(
			"SELECT `xref_id`, `start_date`, `xkey`, `xkey_ext`, `data` FROM `".BIT_DB_PREFIX."liberty_xref`
				WHERE `content_id` = ? AND `item` = 'UNREC' AND `end_date` IS NULL ORDER BY `start_date`, `xref_id`",
			[ (int)$this->mContentId ]
		);
		$ret = [];
		while( $r = $rs->fetchRow() ) {
			$data = !empty( $r['data'] ) ? ( json_decode( $r['data'], true ) ?: [] ) : [];
			$ret[] = [
				'xref_id'     => (int)$r['xref_id'],
				'date'        => (int)$r['start_date'],
				'amount'      => bcadd( (string)$r['xkey'], '0', 2 ),
				'description' => (string)$r['xkey_ext'],
				'plan'        => (int)( $data['plan'] ?? 0 ),
				'via'         => (string)( $data['via'] ?? '' ),
				'note'        => (string)( $data['note'] ?? '' ),
			];
		}
		return $ret;
	}

	/**
	 * A planned line has been paid: add it as an unreconciled transaction (dated the day it is paid, after any weekend or
	 * bank-holiday rule) and move the planned line on to its next date, or archive a one-off. Does not touch any balance.
	 */
	public function markPaid( int $pPlanXrefId, \DateTimeZone $pTz ): bool {
		foreach( $this->getPlanned() as $p ) {
			if( $p['xref_id'] !== $pPlanXrefId ) {
				continue;
			}
			$stored = $this->storeRow( [
				'content_id' => (int)$this->mContentId, 'item' => 'UNREC', 'xorder' => $this->nextOrder(),
				'start_date' => AccountsPlan::adjusted( $p['due'], $p['adjust'], $pTz ),
				'xkey'       => $p['amount'],
				'xkey_ext'   => mb_substr( $p['description'], 0, 250 ),
				'edit'       => json_encode( array_filter( [ 'plan' => $p['xref_id'], 'nominal' => $p['due'], 'via' => $p['via'], 'note' => $p['note'], 'marked' => time() ], fn( $v ) => $v !== '' ) ),
			] );
			return $stored && $this->completePlanned( $pPlanXrefId, $pTz );
		}
		return false;
	}

	/**
	 * End an unreconciled transaction. With a statement line's xref_id it is the match to that line; without one it is
	 * discarded (marked paid by mistake). The row is kept, end-dated, with what became of it in its data.
	 */
	public function endUnreconciled( int $pXrefId, ?int $pLineXrefId = null ): bool {
		$row = $this->mDb->getRow(
			"SELECT `data` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `xref_id` = ? AND `content_id` = ? AND `item` = 'UNREC' AND `end_date` IS NULL",
			[ $pXrefId, (int)$this->mContentId ]
		);
		if( !$row ) {
			return false;
		}
		$data = !empty( $row['data'] ) ? ( json_decode( $row['data'], true ) ?: [] ) : [];
		$pLineXrefId !== null ? $data['matched'] = $pLineXrefId : $data['discarded'] = 1;
		return $this->storeRow( [ 'xref_id' => $pXrefId, 'content_id' => (int)$this->mContentId, 'item' => 'UNREC', 'end_date' => time(), 'edit' => json_encode( $data ) ] );
	}

	/** The statement lines already matched to an unreconciled transaction, so a line is never matched twice. @return array<int,true> */
	public function matchedLineIds(): array {
		$ids = [];
		$rs = $this->mDb->query(
			"SELECT `data` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` = 'UNREC' AND `end_date` IS NOT NULL AND `data` IS NOT NULL",
			[ (int)$this->mContentId ]
		);
		while( $r = $rs->fetchRow() ) {
			$m = (int)( ( json_decode( (string)$r['data'], true ) ?: [] )['matched'] ?? 0 );
			if( $m ) {
				$ids[$m] = true;
			}
		}
		return $ids;
	}

	/** Balances noted by hand, newest first. @return array<int,array{at:int,amount:string}> */
	public function getNotedBalances(): array {
		$rs = $this->mDb->query(
			"SELECT `start_date`, `xkey` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` = 'BALANCE' AND `end_date` IS NULL ORDER BY `start_date` DESC, `xref_id` DESC",
			[ (int)$this->mContentId ]
		);
		$ret = [];
		while( $r = $rs->fetchRow() ) {
			$ret[] = [ 'at' => (int)$r['start_date'], 'amount' => bcadd( (string)$r['xkey'], '0', 2 ) ];
		}
		return $ret;
	}

	/**
	 * Every statement line on the account in date order (then the order they were imported), each with its
	 * running balance from the opening balance.
	 *
	 * @return array<int,array>  date (Y-m-d), epoch, item, desc, amount, out, in, balance, taxYear ('2025-26'), supplier_id / supplier (the contact paid or received from, 0 / '' if not set)
	 */
	public function getStatementLines( \DateTimeZone $pTz ): array {
		$opening = $this->getOpening();
		$balance = $opening ? (string)$opening['amount'] : '0';
		$rs = $this->mDb->query(
			"SELECT x.`xref_id`, x.`item`, x.`start_date`, x.`xkey`, x.`data`, x.`xref`, lc.`title` AS `supplier`
				FROM `".BIT_DB_PREFIX."liberty_xref` x
					LEFT JOIN `".BIT_DB_PREFIX."liberty_content` lc ON lc.`content_id` = x.`xref` AND x.`xref` > 0
				WHERE x.`content_id` = ? AND x.`item` NOT IN (".self::NOT_LINES.") AND x.`end_date` IS NULL
				ORDER BY x.`start_date`, x.`xorder`, x.`xref_id`",
			[ (int)$this->mContentId ]
		);
		$ret = $rowData = [];
		while( $r = $rs->fetchRow() ) {
			$d = ( new \DateTime( '@'.(int)$r['start_date'] ) )->setTimezone( $pTz );
			$data = !empty( $r['data'] ) ? ( json_decode( $r['data'], true ) ?: [] ) : [];
			$rowData[(int)$r['xref_id']] = $data;
			$amount = bcadd( (string)$r['xkey'], '0', 2 );
			$balance = bcadd( $balance, $amount, 2 );
			// UK tax year: 6 April to 5 April.
			$y = (int)$d->format( 'Y' );
			$startYear = $d->format( 'md' ) >= '0406' ? $y : $y - 1;
			$ret[] = [
				'xref_id' => (int)$r['xref_id'],
				'date'    => $d->format( 'Y-m-d' ),
				'epoch'   => (int)$r['start_date'],
				'item'    => $r['item'],
				'desc'    => (string)( $data['description'] ?? '' ),
				'amount'  => $amount,
				'out'     => bccomp( $amount, '0', 2 ) < 0 ? ltrim( $amount, '-' ) : '',
				'in'      => bccomp( $amount, '0', 2 ) > 0 ? $amount : '',
				'balance' => $balance,
				'taxYear' => $startYear.'-'.substr( (string)( $startYear + 1 ), 2 ),
				'supplier_id' => (int)$r['xref'],
				'supplier'    => (string)$r['supplier'],
				'via'         => '',
			];
		}
		return $this->addCrossReferences( $ret, $rowData, $pTz );
	}

	/**
	 * Fill each statement line's 'via': a short note of how it ties to the other side of a PayPal payment.
	 * A bank line the PayPal ledger has been matched to says who was paid; a PayPal funding or payout line says which bank line carried the
	 * money; a PayPal payment or refund paid out says how much of it came from PayPal's own balance, since PayPal spends its balance
	 * before it asks the bank or card for the rest.
	 *
	 * @param  array<int,array> $pRows  statement lines
	 * @param  array<int,array> $pData  each line's decoded data, by xref_id
	 */
	protected function addCrossReferences( array $pRows, array $pData, \DateTimeZone $pTz ): array {
		if( $this instanceof AccountsPaypal ) {
			$funded = $bankIds = [];
			foreach( $pRows as $r ) {
				$d = $pData[$r['xref_id']];
				if( $r['item'] === 'PP_FUND' && !empty( $d['ref'] ) ) {
					$funded[$d['ref']] = bcadd( $funded[$d['ref']] ?? '0', $r['amount'], 2 );
				}
				if( !empty( $d['bank_line'] ) ) {
					$bankIds[(int)$d['bank_line']] = true;
				}
			}
			$bankLabel = [];
			if( $bankIds ) {
				$rs = $this->mDb->query(
					"SELECT x.`xref_id`, x.`start_date`, lc.`title` FROM `".BIT_DB_PREFIX."liberty_xref` x
						INNER JOIN `".BIT_DB_PREFIX."liberty_content` lc ON lc.`content_id` = x.`content_id`
						WHERE x.`xref_id` IN (".implode( ',', array_keys( $bankIds ) ).")"
				);
				while( $b = $rs->fetchRow() ) {
					$bankLabel[(int)$b['xref_id']] = $b['title'].', '.( new \DateTime( '@'.(int)$b['start_date'] ) )->setTimezone( $pTz )->format( 'j M' );
				}
			}
			foreach( $pRows as &$r ) {
				$d = $pData[$r['xref_id']];
				if( $r['item'] === 'PP_FUND' || $r['item'] === 'PP_PAYOUT' ) {
					$r['via'] = !empty( $d['bank_line'] ) ? ( $r['item'] === 'PP_FUND' ? 'from ' : 'to ' ).( $bankLabel[(int)$d['bank_line']] ?? '?' ) : 'not matched to a bank line yet';
				} elseif( ( $r['item'] === 'PP_BUY' || $r['item'] === 'PP_REFUND' ) && bccomp( $r['amount'], '0', 2 ) < 0 && !empty( $d['txn'] ) ) {
					$paid = ltrim( $r['amount'], '-' );
					$fund = $funded[$d['txn']] ?? '0';
					$r['via'] = bccomp( $fund, '0', 2 ) <= 0 ? 'paid from PayPal balance'
						: ( bccomp( $fund, $paid, 2 ) < 0 ? 'part from PayPal balance ('.bcsub( $paid, $fund, 2 ).'), '.$fund.' funded' : 'funded from the bank or card' );
				}
			}
			unset( $r );
		} else {
			foreach( $pRows as &$r ) {
				$d = $pData[$r['xref_id']];
				if( !empty( $d['paypal_line'] ) ) {
					$r['via'] = 'PayPal'.( !empty( $d['payee'] ) ? ': '.$d['payee'] : '' );
				}
			}
			unset( $r );
		}
		return $pRows;
	}

	/**
	 * Merge keys into one statement line's data (a null value removes the key), leaving the rest of it as it is.
	 * For notes about a line that come from elsewhere, such as the PayPal side of a payment.
	 */
	public function setLineData( int $pXrefId, array $pAdd ): bool {
		$r = $this->mDb->getRow(
			"SELECT `item`, `data` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `xref_id` = ? AND `content_id` = ? AND `end_date` IS NULL AND `item` NOT IN (".self::NOT_LINES.")",
			[ $pXrefId, (int)$this->mContentId ]
		);
		if( !$r ) {
			return false;
		}
		$data = !empty( $r['data'] ) ? ( json_decode( $r['data'], true ) ?: [] ) : [];
		foreach( $pAdd as $k => $v ) {
			$v === null ? ( $data = array_diff_key( $data, [ $k => 1 ] ) ) : ( $data[$k] = $v );
		}
		return $this->storeRow( [ 'xref_id' => $pXrefId, 'content_id' => (int)$this->mContentId, 'item' => $r['item'], 'edit' => json_encode( $data ) ] );
	}

	/**
	 * One statement line of this account (not a CONTACT / OPENING / PLAN / BALANCE row), with its supplier.
	 *
	 * @return array|null  xref_id, item, date (epoch), amount, desc, supplier_id, supplier
	 */
	public function getLine( int $pXrefId ): ?array {
		$r = $this->mDb->getRow(
			"SELECT x.`xref_id`, x.`item`, x.`start_date`, x.`xkey`, x.`data`, x.`xref`, lc.`title` AS `supplier`
				FROM `".BIT_DB_PREFIX."liberty_xref` x
					LEFT JOIN `".BIT_DB_PREFIX."liberty_content` lc ON lc.`content_id` = x.`xref` AND x.`xref` > 0
				WHERE x.`xref_id` = ? AND x.`content_id` = ? AND x.`item` NOT IN (".self::NOT_LINES.")",
			[ $pXrefId, (int)$this->mContentId ]
		);
		if( !$r ) {
			return null;
		}
		$data = !empty( $r['data'] ) ? ( json_decode( $r['data'], true ) ?: [] ) : [];
		return [ 'xref_id' => (int)$r['xref_id'], 'item' => $r['item'], 'date' => (int)$r['start_date'],
			'amount' => bcadd( (string)$r['xkey'], '0', 2 ), 'desc' => (string)( $data['description'] ?? '' ),
			'supplier_id' => (int)$r['xref'], 'supplier' => (string)$r['supplier'] ];
	}

	/**
	 * Sets (or with 0 clears) who a statement line was paid to or received from: the contact's content_id goes in the
	 * row's xref column. Only that column is written; the import key, amount and description are left as they are.
	 */
	public function setLineSupplier( int $pXrefId, int $pContactId ): bool {
		$line = $this->getLine( $pXrefId );
		if( !$line ) {
			return false;
		}
		return $this->storeRow( [ 'xref_id' => $pXrefId, 'content_id' => (int)$this->mContentId, 'item' => $line['item'], 'xref' => $pContactId ] );
	}

	/**
	 * Adds the contact search for the CONTACT item's picker (read by liberty's link picker
	 * template); everything else is left to the base implementation.
	 */
	public function enrichXrefDisplay( array &$pXrefInfo ): void {
		parent::enrichXrefDisplay( $pXrefInfo );
		if( ( $pXrefInfo['item'] ?? '' ) === 'CONTACT' && defined( 'CONTACT_PKG_URL' ) ) {
			$pXrefInfo['lookup'] = [
				'url'    => CONTACT_PKG_URL.'includes/lookup_contact.php',
				'params' => [ 'type' => 'contactbusiness' ],
				'label'  => 'Contact',
				'help'   => 'The contact record for the bank or service holding this account.',
			];
		}
	}

	public function getDisplayUrl( $pContentId = null ) {
		return ACCOUNTS_PKG_URL.'view_account.php?content_id='.( $pContentId ?: $this->mContentId );
	}

	public function getEditUrl( $pContentId = null, $pMixed = null ) {
		return ACCOUNTS_PKG_URL.'edit_account.php?content_id='.( $pContentId ?: $this->mContentId );
	}
}
