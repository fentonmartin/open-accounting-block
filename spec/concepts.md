# Concepts

The rules every implementation of open-accounting-block follows, whatever language or host it runs in. The exchange format ([exchange-format.md](exchange-format.md)) is how these rules travel between systems. Where a rule has a test, the fixture in `spec/fixtures/` is the shared proof.

## 1. Money

Amounts are decimal strings, never floats: `"1250.50"`. Arithmetic is exact (integers or an arbitrary-precision decimal type). Format v1 allows up to six decimal places. Rounding is the host's decision and is applied before an amount enters the ledger, never inside it.

## 2. Accounts

An account has an `id` (stable, never reused), a `code` (what people read, may change), a `name`, and one of five types: asset, liability, equity, income, expense.

An account is either a **posting account** or a **header** (`posting: false`, or any account that has children). Entries post only to posting accounts. A posting on a header makes reports count it twice or lose it, so a checker flags it.

A child must have the same type as its parent. Otherwise money moves between statements, for example an expense filed under an asset.

## 3. Roles

The engine never looks an account up by code. It looks it up by **role**: `cash`, `receivable`, `inventory`, `payable`, `tax_payable`, `equity`, `revenue`, `returns`, `shipping`, `cogs`, `expense`, and the intercompany roles `ic_receivable`, `ic_payable`, and the transfer roles `transfer_gain` (income) and `transfer_loss` (expense), and the asset roles `fixed_asset`, `construction_in_progress`, `accumulated_depreciation` (asset), `depreciation_expense`, `asset_loss` (expense) and `asset_gain` (income). One account carries a role at a time.

Each role needs an account of one type: `cash`, `receivable`, `inventory` are assets; `payable`, `tax_payable` are liabilities; `equity` is equity; `revenue`, `returns`, `shipping` are income; `cogs`, `expense` are expenses; `ic_receivable` is an asset and `ic_payable` a liability. A role needs a posting account, never a header.

Why: a business renames and recodes accounts. If the engine followed codes, renaming would split history. When a role moves to another account, only new postings use it; entries already posted stay where they were posted.

## 4. Journal entries

An entry has a date, a status, and two or more lines. Each line is a debit or a credit of one account. The sum of debits equals the sum of credits, always, including in a draft.

Status is `draft` or `posted`:

- A **draft** is outside every report until it is posted.
- A **posted** entry is never edited and never deleted.

An entry that a person writes is **manual** (`source.kind` is `manual`, or absent). An entry that a document produced carries that document's kind (`sale`, `purchase`, ...). A person reverses or amends manual entries; a document entry is corrected on its document, which reverses it when it is edited or deleted.

## 5. Corrections

A wrong posted entry is answered by a new, visible entry.

- **Reverse.** A second entry that swaps every debit and credit, dated at the original's own date, so the period it was wrongly in nets to zero. An entry is reversed once. A reversal is never reversed; post a new entry instead.
- **Amend.** In one step: reverse the old entry, post the corrected one, link the two (`reverses`, `amends`), and record a required reason.
- **Document edits.** An entry that a document produced (a sale, a payment, a purchase) is corrected on the document. Editing it reverses what was posted and posts it again at the document's own date. Deleting the document reverses.

Because the ledger only grows, two systems that hold copies can exchange entries without conflicts (see [sync.md](sync.md)).

## 6. Idempotency

Every entry carries a `key`, derived from its source: `<kind>:<source id>:<revision>`, with a suffix such as `:reversal` where one source makes more than one entry. Importing or syncing the same entry twice never creates a second one. A draft is replaced by key, so a document never leaves two drafts behind.

## 7. Posting modes and automation

For each kind of document the business chooses **auto** (the entry posts by itself) or **draft** (it waits for a person). Only the entry a document makes new follows the choice. A reversal of a posted entry always posts, or the correction would not take effect.

An automation switch turns all automatic posting on or off, and a baseline date keeps documents created before it out of the ledger. Turning the switch back on does not back-fill what was missed; the coverage check lists it.

## 8. Cost of goods

A sale's cost is the cost of the goods at the time of the sale. The posted entry is the snapshot: a later change of product cost never restates a sale already made. Cost methods: off, manual, moving average, FIFO. When a company switches to FIFO, the stock on hand becomes one opening layer at the product cost, sold before any dated layer. A receipt that is edited or deleted is taken out of the average only while its units are still in stock; otherwise the cost stays. Batch and serial items cost what the batch or serial actually cost. Each posted line keeps the cost it was posted at, so a line posted at zero can be found and repaired alone.

Moving average cost, with an example: 10 units on hand at 6000 and 10 more received at 8000 make the new cost 7000, that is (10 x 6000 + 10 x 8000) / 20. Stock below zero is not counted. A cost of zero means "not known yet", so the first priced receipt sets the cost instead of being averaged with nothing. A free line and a service change nothing. What counts as the price of a purchase line is its landed cost: the document's discount, tax and shipping shared over its lines in proportion to their value (10 units at 6000 plus 20000 shipping cost 8000 each). Editing or deleting a received purchase takes it out of the average and puts the edited one in, but only while its units are still in stock; once some are sold the mix cannot be undone and the cost stays. A cost keeps four decimals.

Profit per sale. Sales (income on the sale's entries less income on its returns' entries) less cost of goods is the gross profit; less the expenses tied to the sale and a commission is the net profit. A sale's figures cover all its entries whatever their date, and the net profit of all sales plus their commissions equals the profit and loss when nothing else was booked. The business overview is the profit and loss of a period, set against the period before, with the top accounts, twelve months and the closing balances.

## 9. Tax

On a sale the whole total first goes to revenue. A second entry then moves the tax to a tax-payable account and the shipping to its own account, so what remains in revenue is never negative. A return does the reverse. Which accounts, and whether prices include tax, is the accountant's call; the engine measures and posts.

## 10. Periods

Year close is one balanced entry that zeroes every income and expense account into retained earnings, once per year. The profit and loss leaves it out; the balance sheet keeps it.

## 11. Health

A checker reads the books (it never writes; where it needs facts such as the stock value or the list of documents, the caller supplies them) and reports postings that make a report wrong: entries that do not balance, postings on headers, type mismatches, entries left behind by a deleted document, balances on the wrong side, inventory that disagrees with stock, completed sales posted at zero cost, and documents that should have an entry and have none. Every finding names its fix: reclassify, reverse, recalculate, or review by a person. Fixes are correcting entries; nothing is edited. A "what would change" step shows the effect per account before anything is confirmed.

## 12. Who decides

The engine does not give tax or legal advice. Where a rule depends on policy (cost method, whether prices include tax, what to capitalise, useful lives), the engine exposes a setting and the business's accountant decides.

Business ratios (margin, runway, liquidity, days of stock) are not part of the engine. Their inputs are in the profit and loss and balance sheet reports; a host can compute them.
