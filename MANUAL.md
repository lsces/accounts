# Accounts — user guide

A light ledger for a sole trader's self-assessment: load your bank statements, say who each payment
went to, and see what is coming up. Cash basis (money counted when it moves), no VAT, no payroll, no
invoicing. For how it is built, see `DEVELOPER.md`.

Everything needs a login. By default only an administrator can see or change anything.

## Accounts

The front page (**Accounts** in the menu) shows, from top to bottom:

- **Next 28 days** — the planned payments and receipts not yet marked paid across your bank accounts. An opening
  balance line comes first, then one balance column for each cash account (so you can see when one needs topping
  up from another; a balance below nothing is red) and the combined total last. A line whose date has come is marked
  **due** and stays, still counted in the balances, until you tick it; noting a balance never removes it. Press the tick on a line when it has been paid: it becomes a transaction on that account
  waiting for its statement line. The foot gives total paid out, total paid in and what is spare.
- **Balances** — each account's balance, and where it came from (last statement line, a balance you noted,
  or the opening balance). To correct it from your bank's app, type the figure in the box and **Save balances**.
- **Accounts** — every account with its kind, bank contact and number of lines.

**New account** asks for:
- *Kind* — **Bank or other account**, **Rent account (tenancy ledger)** or **PayPal**. It cannot be changed
  later, because each kind has its own types of line.
- *Name*.
- *Contact* — the bank or service holding it, picked from your contacts by typing.
- *Opening balance* — the balance before the first line you load.
- *Counts as cash* — untick for something that is not money in hand, such as a tenancy ledger, to keep it
  out of the forecast.

## Viewing an account

Three icons at the top right of an account page lead to **Planned lines** (calendar), **Import statements**
(down arrow; bank accounts only) and **Edit** (pencil). The page lists every line, newest first, with date, type, description, supplier, money out, money in
and the running balance, 20 to a page (use the page bar at the foot, or type a page number). A **tax year**
selector shows one year; the balance shown is still the true running balance. Tax years run from 5 April.

## Loading statements

Open the account, then use the **Import statements** icon (down arrow, top right).

1. Choose one or more files: business statements as **CSV**, personal statements as **PDF**.
2. **Preview** shows how many lines are new and how many are already held, and whether the printed
   balances on the statement agree with the lines. Types the package does not know are filed as
   *Other bank transaction*.
3. **Import** adds the new lines. Loading the same statement twice adds nothing, so overlapping files are safe.

### Checks that a statement is for this account

The import page names the account it is importing into, with its sort code and number, above the files. Before
anything is imported the preview also checks:

- **The account number.** A statement PDF prints its sort code and account number, and a business CSV download has
  the number in its file name. If it names a different account from this one, the preview says **Wrong account?**
  and the import is blocked; nothing is imported, even if the page is submitted anyway. This needs the account's
  own sort code and number, entered on **Edit** (bank accounts only: each account holds its own, so two accounts at the
  same bank are told apart). A personal CSV has no number in it or its name, so it is checked by balance only. If the
  account has no number yet, the preview offers a tick to record the one the statement shows, to be used only when
  you are sure it is the right account.
- **The balance follows on.** The balance the statement implies just before its first new line must equal what the
  account holds the day before. If it does not, the preview shows both figures and the import needs the "Import
  anyway" tick, because a gap (an earlier statement not loaded yet) looks the same as the wrong account.

Each file you import is kept (with the text read out of a PDF beside it), and listed at the foot of the
import page. After an import, lines are linked to suppliers automatically where a rule already exists
(see below), and the page tells you how many.

## Suppliers

Each line can be linked to the contact it was paid to or came from. The contacts offered are those marked with the *Accounts* list
(entries *Business supplier* and *Household supplier*), on any account, because a personal account sometimes pays a business
supplier and the other way round. People count too: a transfer to a family member is a person contact marked in the same way. Mark a
contact from its **Contact Lists** tab in the Contact package; a contact that is not marked is not offered. An administrator can add
entries under **Liberty admin > Xref Lists**.

On an account's page, each line has a **Set** (or **Change**) button:

1. Start typing the contact's name and pick it from the list. **Clear** removes a link.
2. **Statement text** is filled in with a suggestion: the start of the description, before any invoice or
   phone number. Edit it to the part that stays the same every time (`Acmehost`, not `Acmehost INV123`).
3. With **Fill forward** ticked (the default), every other unlinked line containing that text is linked
   too, and the text is remembered, so future imports link the same way.
4. **Replace** also moves lines that already have a *different* supplier, including ones you set by hand.
   Use it to correct a rule that was too broad: give the instalment provider the text `PAYLATER` and tick Replace to take
   its lines off the shop they were first linked to. Lines already on that supplier are left alone.
5. **Save** returns to the same page of the statement.

How matching works: capitals do not matter; if several texts match one line the longest wins; without
Replace a line that already has a supplier is never changed, so a choice you made by hand stays.

Short texts (four letters or fewer, such as `SQ` or `EB`) match only as a whole word, so `SQ` finds `SQ *COFFEE` but not `SQUARE`.
Longer texts match anywhere in the line.

**Your own sales.** Give the contact that stands for your own business the statement text `@sale`. Every PayPal sale line is then
linked to it, whatever the wording, and the customer's name stays on the line. Bank-side sales (transfers, cheques) use ordinary
statement text as above.

Cash withdrawals are best given a *Cash* contact with the text that starts every cash-machine line on your statement (for example `CASH`). Anything business that is
bought with cash will not be traceable, so pay for business items by card.

Statement text is also kept on the contact itself (Statement text entries on its page).

## Planned lines (the forecast)

The **Planned lines** icon (calendar) on an account lists what is expected but has not happened. Each planned line has:
- *Due* date, *What*, direction (**Paid out** or **Paid in**) and amount;
- *Repeat* — once, weekly, every 2 or 4 weeks, every 30 days, monthly, every 6 months or yearly — and an optional last date;
- *Working-day rule* — leave on its date, or pay the working day before or the next working day, for payments
  that move for weekends and bank holidays (a Monday pension paid the Friday before when Monday is a bank
  holiday). England and Wales holidays are known; a one-off extra holiday is not;
- *Via* — direct from the account, or through PayPal; and a note.

**Done** marks a line paid: a repeating line moves to its next date, a one-off is put away (not deleted).
**Remove** deletes it from the forecast. Planned lines are never counted as income or expense.

## Paid, but not on the statement yet

A planned line is a rolling template, not a transaction. When one has been paid, press its tick (on the front
page or the account's Planned tab). That adds a real transaction to the account, marked
*awaiting statement*, and the planned line rolls on to its next date. It does not change any balance: the balance
you note is what the bank shows today, after you have cleared up what was paid.

A planned line that is due but not paid yet stays in the planned lists, marked **due**. Nothing moves by itself.

The account's **Unreconciled** tab lists only the transactions you have marked paid that are waiting for a
statement. They are also at the top of the Statement tab, marked *awaiting statement*, with the running balance carried on from the last statement line. The balances the
bank printed, and the balance you note, are not changed by them.

Everyday spending is not entered by hand: it arrives with the statement.

When you **import a statement**, the preview lists the awaiting transactions it will match to statement lines
(the same amount, dated up to 3 days before to 10 days after the day it was paid, one line each) and the
noted balances it can check against a printed balance for the same day. Importing adds every new line and clears the
matched transactions by itself. One the import could not pair stays on the tab; pick its statement line from the
list beside it and press the tick to match it by hand, or use the bin if it was marked paid by mistake.

## PayPal

Make a **PayPal** account (kind PayPal) and import PayPal's activity CSV on it with the **Import statements** icon. PayPal is a ledger with
its own balance, so every row that moves it is kept: sales, payments made, deposits from the bank or a card, refunds, and what it paid back
out. The preview shows the new lines by type and checks PayPal's printed balance against them, so a missing row shows.

PayPal spends its own balance first and only then asks the bank or card for the rest, so a payment can be wholly, partly or not at all funded
from the bank. Each payment line says which: "paid from PayPal balance", "part from PayPal balance (3.40), 6.60 funded" or "funded from the bank
or card". A refund you have to pay out when PayPal has already spent the money is funded from the bank the same way.

The import then pairs each deposit and payout with the bank line that carried it (the same amount, dated from a day before to ten days after,
on either bank account). The pair is noted on both sides: the PayPal line says which bank line, and the bank line says who was really paid ("PayPal:
a supplier's name"). If a bank line only says PayPal, that name is what you can use to set its supplier, and a supplier's statement text can match
it. Importing a bank statement later pairs whatever it can, so the order you import in does not matter.

The PayPal account's **Unmatched** tab lists deposits and payouts with no bank line yet (often because the bank statement is not imported yet) and
bank lines naming PayPal with no PayPal line. Pair one by hand from the list beside it if it will not pair by itself.

## Rent accounts

A rent account is a tenancy ledger: rent charged, housing benefit and payments made, rolling on year to
year. It is kept separate from your bank accounts, whose direct debits to the landlord are the other side
of it, and by default is not counted as cash.

## Not built yet

- Treatment of each line (income, expense, transfer, not claimed) and the year-end report for the return.
