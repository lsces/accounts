# accounts — developer reference

How the package is built. The user guide is `MANUAL.md`. No tables of its own: everything is
`liberty_content` plus `liberty_xref` rows.

## Scope

Single-entry, sole-trader bookkeeping for a self-assessment return, cash basis. Not double-entry, no
VAT, no payroll, no company accounts, no invoicing.

## Content model

An account is its own content type, a pure `liberty_content` record whose title is the account's name
(same shape as `health`'s day object). Three kinds, chosen at creation and not changeable:

| Class | guid | Holds |
|---|---|---|
| `AccountsAccount` | `accountsaccount` | bank account: the bank's Type items, statement import |
| `AccountsRent` | `accountsrent` | tenancy ledger (RENT, HB, PAY); not cash in hand |
| `AccountsPaypal` | `accountspaypal` | PayPal's own ledger: PP_SALE, PP_BUY, PP_FUND, PP_REFUND, PP_PAYOUT, PP_OTHER; see PayPal |

`AccountsAccount::loadFor( $contentId )` returns the right subclass. Content types register themselves
when a class is first constructed; the installer's `registerContentObjects` is not consumed anywhere.
The Contact record for the bank or service is linked by a `CONTACT` xref row (xref = that contact's
content_id, one per account) and supplies sort code, number and addresses. Whether an account counts as
cash (front-page forecast) is the content preference `accounts_cash` (`n` = not cash; default `n` for rent).

### Vocabulary (`admin/schema_inc.php`)

The whole vocabulary is in the package install, so a clean install is complete. A site's own extras go
in a local scheme (`config/local/xref_schemes/`, applied from liberty's Local Scheme page).

- Groups: `general` (all three kinds), `transactions` (all three), `planned` (bank, rent).
- `CONTACT` (all three); `OPENING`, `PLAN`, `BALANCE`, `UNREC` (bank, rent).
- Statement-line items, `multiple=1`, 16 types: bank `DD BP CR VIS CTL DR TFR ATM OBP BANK_OTHER` (the
  bank's own Type column; `CTL` is the bank's `)))`); rent `RENT HB PAY`; PayPal `PP_SALE PP_BUY PP_FUND PP_REFUND PP_PAYOUT PP_OTHER`.
- `STMT` on `contactbusiness` (group `links`) and `contactperson` (group `contact`): a statement-text rule.
- The file begins with `unset( $gBitInstaller->mPackages[ACCOUNTS_PKG_NAME]['defaults'] )`. The installer's
  cached `$gBitSystem` carries each package's seed list back on every page view, and
  `registerSchemaDefault()` appends again, so seeds would run two or three times and die on the first unique
  key. The clean fix would be in `BitSystem::registerSchemaDefault()` (shared kernel, not done).

### Statement line row

Item = the line's type. The direction of money is the sign of the amount, never the type.

| Column | Holds |
|---|---|
| `content_id` | the account |
| `item` | type code (DD, BP, ... RENT, PP_SALE) |
| `start_date` | transaction date (epoch); the tax year is derived from it |
| `xkey` | signed amount, negative = paid out |
| `xkey_ext` | import key (below) |
| `xref` | supplier: a contact's content_id; null/0 = unset |
| `data` (json) | `description`, `source` (file), `balance` (printed running balance), `code`; also `treatment`, `claim`, `note`; PayPal adds `gross`, `fee`, `net`, `status` |

Import key: `'h'.substr( sha1( "YYYY-MM-DD|amount|type|description|nth" ), 0, 24 )`, where `type` is the raw
bank type (`)))` not `CTL`) and `nth` counts identical lines within the parsed file. A repeat import
therefore adds nothing. Descriptions are stored with HTML entities decoded
(`html_entity_decode( ..., ENT_QUOTES | ENT_HTML5 )`).

`OPENING` (xkey = balance before the first line), `BALANCE` (a balance noted by hand, `start_date` = as at),
`PLAN` (see Forecast), `UNREC` (see Unreconciled). Rows are end-dated rather than deleted. `AccountsAccount::NOT_LINES` is the
quoted list of items that are not statement lines (`CONTACT OPENING PLAN BALANCE UNREC`) for every `NOT IN` that means 'statement lines'.

Writing: `LibertyXref::store( $hash )` takes the hash **by reference** (a variable, never a literal). A
partial update passes `xref_id` and only the fields to change. `isset( $hash['xref'] )` stores the xref
(0 clears). `verifyItemDefined` refuses undefined items on new rows.

## Classes

- `AccountsAccount` — account record; `getStatementLines()` (lines with running balance, tax year, supplier
  id/title via a LEFT JOIN on liberty_content), `getLine()`, `setLineSupplier()`, opening/balance/planned
  helpers, `isCash()`, `getCurrentBalance()` (newer of last line and latest noted balance).
- `AccountsStatementCheck` — what a statement says it is for, checked before import (pure functions, no database): the
  sort code and number from the PDF text (`pdftotext -layout`; the dashed `dd-dd-dd` + eight digits pair printed in the
  page header, most frequent wins, so another account named in a transfer line does not) or, failing that, from the file
  name (an eight-digit run that is not a date); `compareNumber()` gives ok / mismatch / unchecked; `impliedBefore()` and
  `continuity()` compare the balance the statement implies before its first new line with the account's.
  The account keeps its own `accounts_sortcode` (six digits) and `accounts_number` (eight) as content preferences
  (`AccountsAccount::getBankDetails()` / `setBankDetails()`; edited on `edit_account.php`, bank accounts only; PayPal and
  rent accounts have none). `import_statement.php` enforces both on `do_import` as well as in the preview: a number mismatch
  is refused outright, a continuity gap needs the `confirm_gap` tick; an account with no number recorded is offered
  `save_details`.
- `AccountsImport` — CSV import and de-duplication; `store()` ends with `AccountsSupplier::fill()` for the
  account and returns the number linked. Files archived under `storage/accounts/archive/<account id>/`.
- `AccountsPdfStatement` — personal statement PDF to the same CSV the business download gives, via
  `pdftotext -bbox` (words with positions). Type, description rows and amount are placed by column; the
  amount is paid out, paid in or balance by which right-hand column it ends in. Checks opening + lines =
  closing.
- `AccountsPlan` — repeat rules, bank-holiday maths, `occurrences()`.
- `AccountsSupplier` — statement-text rules (below).

## Suppliers

`STMT` rows: xkey = statement wording, xkey_ext = note. `AccountsSupplier`:

- `suggest( $description )` — words up to the first one containing a digit or `*`, trailing ` -,:;/` stripped;
  the whole description if it starts with a number.
- `rules()` — every live STMT row on a business or person contact, longest text first.
- `ruleMatches( $text, $description, $item )` — a text of `WHOLE_WORD_MAX` (4) characters or fewer matches only as a whole word (letters/digits either side stop it); longer text matches anywhere; the text `SALE_RULE` (`@sale`) matches every line whose item is `PP_SALE` and ignores the wording.
- `addRule( $contactId, $text )` — once per contact and text, case-insensitive.
- `fill( ?$accountId, ?$rules, $replace )` — links lines whose html-decoded description contains a rule's text,
  case-insensitively, longest text wins. Only lines with no supplier unless `$replace`; a line already on the
  rule's contact is skipped. Runs after every import and from `edit_line.php`.

`edit_line.php` (permission `p_accounts_update`): the line read-only, a typeahead over contacts
(`BitComponentTypeahead` to `contact/includes/lookup_contact.php`, both business and person), the match text
prefilled from `suggest()`, and checkboxes Fill forward (default on) and Replace. Save sets the supplier;
with text and Fill forward or Replace it adds the rule and fills (Replace: `fill( null, [[ text, contactId ]], true )`)
and redirects to `view_account.php?...&filled=N`.

Gotcha: `KernelTools::detoxify( $_GET, true, false )` in `setup_inc.php` html-escapes every `$_GET` value,
so `&` reaches a lookup as `&amp;`. `lookup_contact.php` decodes it with `htmlspecialchars_decode( ..., ENT_NOQUOTES )`.
Other typeahead lookups (food, stock) likely have the same fault.

## Forecast

`PLAN`: `start_date` = next due date, `xkey` = signed amount, `xkey_ext` = what it is, JSON = `repeat`
(`weekly 2weekly 4weekly 30days monthly 6monthly annually`), `until` (Y-m-d), `via` (paypal), `adjust` (`prev`/`next`),
`note`. Marking a repeating line done moves it to its next date; a one-off is archived. Never counted in
reports. `adjust` shifts the day shown to the working day before/after; the repeat keeps counting from the
nominal date. England and Wales bank holidays are computed (Easter, May and August Mondays, substitutes); a
one-off extra holiday is not known.

Front page (`index.php`, `list_accounts.tpl`): next 28 days across cash accounts, one row per occurrence, an opening-balance row
first (each account's `getCurrentBalance()` and its date), then a running balance per cash account (`$f['bal'][account_id]`,
negative flagged) and the combined total (`$f['balance']`). Balances noted by hand are `BALANCE` rows. `getUnpaid()` lists every
occurrence from each planned line's current due date, past or future; a date or a balance never removes one, only
`markPaid()`, `completePlanned()` or `archivePlanned()` called by a person. Those dated today or earlier are flagged
`overdue`. Only the occurrence at the planned line's current due date can be marked paid (`movable`).

## PayPal

A PayPal account is a ledger of its own with its own balance, imported from PayPal's activity CSV (the "CSR" download or the older
Download layout; `AccountsImport::parsePaypalCsv()`, on `import_statement.php` for a PayPal account). Every row that moves the balance is a
line; rows with no money moved and rows PayPal did not complete are counted, not stored. `paypalItem()` decides the item from the
description and the sign: `PP_SALE` (money in from a customer), `PP_BUY` (payment made), `PP_FUND` (a deposit from the bank or a card), `PP_REFUND`,
`PP_PAYOUT` (withdrawal to a bank or card), `PP_OTHER` (holds, reversals, unknown descriptions, which the preview also lists). The line's `xkey`
is the net; data: `gross`, `fee`, `net`, `txn` (PayPal's transaction id, the import key's source), `ref` (the reference transaction id it carries),
`name` (the other party), `postage`, `balance` (PayPal's printed balance after the row, so `checkBalances()` shows a missing row). There is no
opening balance: the ledger starts at nothing.

PayPal spends its own balance before it asks the bank or card for the rest, so a payment may be paid wholly from balance, partly, or wholly
funded. A funding line's `ref` names the payment or refund it paid for. `getStatementLines()` shows this as each line's `via` (a payment's share
from PayPal's balance, a funding line's bank line, a bank line's payee), built in `addCrossReferences()`.

`AccountsPaypalLink::run()` (called at the end of every import that adds lines, so either side arriving completes pairs) pairs each unpaired
`PP_FUND` / `PP_PAYOUT` with an unpaired bank line that mentions PayPal: equal amount, opposite sign, the bank line dated from a day before to ten days
after, one each, closest date first (`AccountsReconcile::match()` with `$pOpposite`). Both sides are noted in the line data: the PayPal line's
`bank_line` / `bank_account`, the bank line's `paypal_line` and `payee` (read from the row `ref` points at; a refund is `refund to` / `refund from`).
`AccountsSupplier::fill()` matches a rule's statement text against the payee as well as the bank's wording, so a bank line that only says PayPal can
reach its supplier through the payee. A pair made by hand (the PayPal account's Unmatched tab) is the same, and a later run never touches a paired line.
Vocabulary: the six `PP_*` items are in `admin/schema_inc.php`; an install made before `PP_FUND`, `PP_BUY` and `PP_REFUND` needs them from the local scheme.

## Unreconciled

A planned line is a rolling template, not a transaction. `markPaid( $planId, $tz )` adds a `UNREC` row (`start_date` = the
day paid after any weekend rule, `xkey` = signed amount, `xkey_ext` = what it is, JSON `plan`, `nominal`, `via`, `note`,
`marked`) and rolls the planned line on (`completePlanned()`). `UNREC` rows are listed above the statement lines on the Statement tab (first
page; all years or the newest) but are not statement lines: the list shows a running balance carried on from the last statement line through
them (computed in `view_account.php` only); they never change `getCurrentBalance()`. `endUnreconciled( $id, $lineXrefId )` end-dates the row with `matched` = the statement
line's xref_id (no line id: `discarded`). Index action: `index.php` POST `mark_paid` (planned xref_id) + `account_id`;
`view_account.php` POST `mark_paid`, `reconcile_unrec` (+ `line[<id>]`), `discard_unrec`; all need `p_accounts_update`.

`AccountsReconcile::match()` pairs rows with lines: equal amount, line dated `DAYS_BEFORE` (3) before to `DAYS_AFTER` (10) after the paid
date, one line per row, closest date first; ties settled by paid date then line order; nothing is guessed. The import preview
(`import_statement.php`) matches against the file's new lines, and `do_import` ends the matched rows with the new line's
xref_id (`AccountsImport::store()` returns `ids` by import key). `compareNoted()` compares a noted balance with the balance the
statement prints for the same day, shown in the preview as agrees / differs. Manual match on the account's Unreconciled tab.

Vocabulary: `UNREC` is in `admin/schema_inc.php`; an install made before it needs it added from the site's local scheme
(rdmcloud's `accounts.php` lists it) or by re-running the package install; a database restore removes it.

## Pages

| Page | Permission | Does |
|---|---|---|
| `index.php` | view | accounts, forecast, balances, note a balance |
| `view_account.php` | view | statement lines, 20 per page via the standard `{pagination}` (`BitBase::postGetList` builds `listInfo`; `page` or `list_page`), tax-year filter `ty` |
| `edit_account.php` | create | create an account (kind, name, contact, opening, cash flag) |
| `import_statement.php` | create | upload, preview, import |
| `plan.php` | update | planned lines |
| `view_account.php` (tab Unreconciled) | update | mark paid, match by hand, discard |
| `edit_line.php` | update | set a line's supplier |

Permissions `p_accounts_view/create/update/expunge/admin`, granted to `admin` only. Requires kernel 5.0.0,
liberty 5.0.2, users 5.0.0, contact 5.0.1.

## Tax year and treatment

The year runs from 5 April and is named for the year it ends in (2026 Accounts = 2025-26). A line's
`treatment` is `income`, `expense`, `transfer` or `not_claimed`, intended per counterparty and carried to its
other lines. A club's reimbursements and the purchases behind them are reported gross on a cash basis; a `claim`
reference in the JSON ties them together for tracing only. **Not built yet:** the treatment list and the
year-end report (headings only, about ten).

## Local site pieces (webstack, not in this repo)

Local scheme `accounts.php` (STMT catch-up), contact type tags B05 Business supplier and B06 Household
supplier, and the Local Imports loaders `accounts_plan_from_sheet.php` and `accounts_rent_from_sheet.php`
(read the `.ods` with ZipArchive) live in the site's `config/local/`.
