# Changelog

Version numbers follow the other tools of this collection.

## Unreleased

- Year close: `YearClose::close()` posts one balanced entry (key `year_close:YYYY`, source kind `year_close`) that zeroes every income and expense account of the year, contra accounts too, into the account with the role equity; a second call changes nothing. Fix: the tax-filing totals (`periodTotals`) now leave the close out like profit and loss does. Five conformance cases (`close_year`, one with two companies, one for the tax filing), a unit test. Feature H1 is available.
- Profit per sale and business overview: `SaleProfit::figures()` (sales less cost of goods, other, linked costs and commission, net profit, margin, whether the sale is in the books; every figure read from posted entries so the sales add up to the profit and loss), `BusinessOverview::overview()` (period totals against the period before or a year back, top accounts, twelve months, closing balances) and `Ledger::sourceTotals()`. `reportTotals()` rows gain `id` and `role`. Seven conformance cases (`check_sale_profit`, `check_overview`, two with two companies), a unit test. Feature F4 is available.
- Consolidated profit and loss and balance sheet: `Reports::consolidatedProfitAndLoss()` and `Reports::consolidatedBalanceSheet()` by group account, with a column per company, the same filters, elimination and translation as the consolidated trial balance. The trial balance gains `from` and `without_close` options. Three conformance cases (`check_consolidated_pl`, `check_consolidated_bs`), a unit test. Feature M3 is available.
- Profit and loss, balance sheet: `Reports::profitAndLoss()` (income less expense for a period, the year-close entry left out), `Reports::balanceSheet()` (every asset, liability and equity account with its balance, zero included, the year close counted, profit not yet closed shown apart so assets equal liabilities plus equity) and `Reports::text()` for a plain-text version. `trialBalance()` gains an include-zero option. Four conformance cases (`check_profit_loss`, `check_balance_sheet`, one with two companies), a unit test. Features F2 and F3 are available.

- Tax summary and tax-filing report: `Tax::lineTax()`, `Tax::documentTax()`, `Tax::summary()` (output, input and net tax over completed sales, received sale returns, received purchases and completed purchase returns; discounted unit price x quantity x rate, capped at the document total) and `Tax::filing()` (balances grouped by the pack's tax code, untagged apart, subtotal formulas as data). Seven conformance cases (`tax_summary`, `tax_matches_ledger`, `check_tax_filing`, one with two companies) prove the summary equals the ledger's tax payable movement; a unit test. Features E1, E2 and E3 are available.

- Oversold coverage and cost trace: `Costing\\Oversold` flags units sold before the purchase that stocks them (priced at the time, not restated) and `cover()` takes them from the layers; `Sale::cover()` reposts the cost at the sale date. `Costing\\Trace` and `Sale::trace()` show, for one sale, each line's cost source, linked expenses and every entry it produced. Eleven conformance cases (`check_oversold`, `check_trace`, `cover_sale`, `trace_sale`, one with two companies), a unit test. Features D5 and D6 are available.
- Posted-cost snapshot and recalculate: `Costing\\PostedCost::recalculate()` keeps each line at the cost it was posted at and fills only lines posted at zero; `Sale::recalculate()` syncs the document at its own date so the cost entry is reversed and reposted, and a second press changes nothing. Eight conformance cases (`check_recalculate`, `recalculate_sale`, one with two companies), a unit test. Features D3 and D4 are available.

- Batch and serial cost: `Costing\BatchSerial::price()` prices a line at what its batches and serials cost, the rest at the product cost; lines not in the own unit keep the product cost; a serial counts once; serials on a return count only when they match the quantity. Ten conformance cases (`check_batch_serial`), a unit test. Feature D2 is available.

- Cost method and FIFO cost: `Costing\Fifo` (layers per receipt; `receive()`, `remove()`, `take()` oldest first and records what it took, `release()`, `restore()` into the layers it came from; uncovered units at a fallback cost), and `Ledger::setCostMethod()` / `costMethod()` with `off`, `manual`, `average` (default) and `fifo`, per company. `off` leaves the cost entry out of sale and return entries and rewrites no history. 18 conformance cases (`check_fifo`, `set_cost_method`, `check_cost_method`).

- Moving average cost: `Costing\MovingAverage` (`receive()`, `revise()`, `landed()`), pure arithmetic on decimal strings. New cost = (on hand x cost + received x price) / (on hand + received); negative stock is not counted, a zero cost is unknown so the first priced receipt sets it, free lines and services change nothing, landed cost shares discount, tax and shipping over the lines, and editing or deleting a receipt takes it out of the average only while its units are still in stock. Four decimals, half up; products of 64-bit amounts are never formed (exact bit-by-bit division). Ten conformance cases, op `check_cost`, a unit test. Feature D1 stays planned until the cost method switch (T10).

- Cash adapter: `Cash::entries()` for expenses, deposits, opening balances, till float and transfers. A category account decides the other side (inactive: the role is used); an opening balance posts once per account; a transfer shows its difference as a gain or loss to new roles `transfer_gain` and `transfer_loss`. New document kind `openings`, `Ledger::accountInfo()`, ops `check_cash_entries` and `sync_cash`, seven conformance cases.
- Payment adapter: `Payment::entries()` for the four payment kinds (customer payment, supplier payment, and the refund of each), with the paying account given as an input and split payments as `parts`; `Payment::documentKind()` gives each kind its own document kind, so edit reposts and delete reverses. New document kinds `purchase_payments`, `sale_return_payments`, `purchase_return_payments`. Five conformance cases and a unit test.

- Purchase adapter: `Purchase::entries()` posts Dr inventory / Cr payable only when the purchase is received (ordered posts nothing, a status change reverses or posts through the document layer); `Purchase::returnEntries()` posts Dr payable / Cr inventory when completed. Purchase tax stays in inventory. New file `php/src/Purchase.php`, seven conformance cases (one with two companies), ops `check_purchase_entries` and `sync_purchase`, a unit test. Feature C2 is now available.

- Sale cost entry: a completed sale with a caller-supplied `cost` adds Dr cost of goods / Cr inventory to its document; a received return puts the cost back. A pending sale posts no cost. The status change, edit and delete reverse it through the document layer. Eight conformance cases (one with two companies), op `sync_sale`, a worked unit test. Feature C1 is now available.

- Sale adapter: `Sale::entries()` and `Sale::returnEntries()` turn a plain sale or sale return (date, total, tax, shipping, optional line tax) into the entries for the document layer: whole total to revenue, then tax and shipping moved out (never more than the total), and the reverse for a return. Accounts by role in the company asked. New file `php/src/Sale.php`, ten conformance cases, op `check_sale_entries`, code `role_missing`. Feature C1 stays planned until the cost step (T05) is built.

- Multi-company documentation: how-it-works sections on consolidation and on money between your own companies, a seventh use case with two companies and a worked consolidated trial balance (run by `php/tests/unit.php`), two FAQ entries, and two prompts (map two charts to one group chart; explain a consolidated difference). The prompt pack now has eleven prompts.

- Multi-company exchange format (still version 1, additive): `companies`, `group_accounts`, `chart_maps` and `rates` at the top, `company` on accounts and entries, `link` on entries. `exportAll()` and `importAll()` (with dry run) carry the whole installation; one company alone is a plain file. The JavaScript checker validates per company (balance, codes, roles and keys per company, own accounts only, mapping type rule, rates). Worked example `spec/fixtures/multi-company.json`. New file `php/src/Exchange.php`; three conformance cases; ops `round_trip_all`, `import_all_doc`. Feature M6 is available.

- Currency translation: `setRate()`, `rates()` and the consolidation option `group_currency`. Assets and liabilities at the closing rate, income and expense at the average rate, equity at the historical rate; each account balance translated once, rounded half away from zero; the difference shown as its own equity row so the combined total stays zero. Missing rate: refused with `rate_missing`, never guessed. New file `php/src/Rates.php`; eight conformance cases; op `set_rate`. Feature M5 is available.

- Intercompany: roles `ic_receivable` and `ic_payable`, the `link` option on `record()` (stored with the entry, kept by a reversal), `intercompanyCheck()` listing one-sided and mismatched links, and the consolidation option `eliminate_intercompany`, which leaves out the balances of matched links and the income and expense that cancel across the two companies. Mismatched and one-sided links are never eliminated. Old databases gain the `link` column in place.
- Document layer: `documents()->sync()` makes the entries of a document exactly the given set (unchanged stay, changed ones are reversed at their date and reposted at the document's date, dropped ones are reversed, drafts are replaced or discarded) and `documents()->delete()` reverses it all. Idempotent, all or nothing, respects posting modes and the baseline, per company. Keys `kind:id:n` with a generation suffix on a repost. New file `php/src/Documents.php`, helpers `documentEntries()`, `discardDraft()`, `atomic()`; eight conformance cases; code `not_draft`. Feature B5 is available.

- Consolidated trial balance: `consolidatedTrialBalance()` over a subset of companies, with a column per company and a combined total per group account, filters (as of, account type, group branch), an explicit way to handle unmapped balances (refuse, flagged line, or only that line), and drill-down to company, account and entry ids. Read only; same currency only for now. New file `php/src/Consolidation.php`; seven conformance cases; codes `unmapped_balances`, `currency_mismatch`, `bad_option`.
- Group chart and mapping: `addGroupAccount()`, `mapAccount()` (many to one, same type, one mapping per account per scheme, several schemes), `unmapped()` coverage, `groupBalances()`; new file `php/src/ChartMaps.php`. Five conformance cases; codes `map_type_mismatch`, `unknown_group_account`, `bad_group_account`, `bad_scheme`.
- Multi-company core: `addCompany()`, `company($id)` (books scoped to one company, new file `php/src/CompanyBooks.php`), `companies()`. Account codes, roles, entry keys and posting modes are unique per company; an entry naming another company's account is refused (`cross_company`). Old methods on `Ledger` mean the `default` company. A database made by the previous version is upgraded in place on open (`php/src/Companies.php`). Six conformance cases; codes `cross_company`, `unknown_company`, `duplicate_company`, `bad_company`.
- Posting modes and the automation switch: `setPostingMode()`, `setAutomation()` with a baseline date, and `policyFor()` (`posted`, `draft` or `skipped`). A reversal always posts. New file `php/src/PostingPolicy.php`; five conformance cases; codes `unknown_kind`, `bad_mode`.
- Protected accounts: `deleteAccount()` and `changeType()` refuse a role account (`role_protected`), an account with postings (`has_postings`) and a header with children (`has_children`).
- Starter chart (`php/data/charts/starter.json`) with `Ledger::importChart()`, idempotent by account code.
- Localisation packs: `Ledger::applyPack()` and a small Indonesian sample (`php/data/packs/id.json`), clearly not full coverage.
- Six new conformance cases and four new refusal codes (`role_protected`, `has_children`, `bad_chart`, `bad_pack`).

## 26.0.5

Core engine, stage 1.

- PHP engine (`php/`), no dependencies beyond PDO with SQLite: accounts and roles, drafts and posted entries, reversal, amendment, idempotency by key, trial balance, import and export of the exchange format with a dry run.
- Exact money as integers (millionths); no floats.
- Conformance cases (`spec/conformance/`): 20 behaviours any implementation can run.
- Features A1, A2, B1, B2, B3, B4 and B6 are now available.

## 26.0.4

Initial specification release.

- Concepts, exchange format v1 (JSON schema, worked example), sync design, feature list.
- Reference checker and trial balance (`cli/oab.mjs`), exact decimal arithmetic.
- AI pack: agent contract, Hermes skill, nine prompts.
- Documentation site for GitHub Pages: overview, features, use cases, install, data and sync, AI, support.
