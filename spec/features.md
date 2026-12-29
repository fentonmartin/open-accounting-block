# Features

Generated from `spec/features.json` by `npm run build:docs`. Do not edit by hand.

Status: `available` works today. `planned` is specified and not built.

## Chart of accounts

The map every report is read from.

| ID | Feature | Status | What | Why |
|---|---|---|---|---|
| A1 | Account tree | available | Five account types, header and posting accounts, children that keep their parent's type. | Posting on a header makes a report count it twice or lose it. A child of another type moves money between statements. |
| A2 | Roles, not codes | available | The engine finds cash, receivable, inventory, payable, tax payable, equity, revenue, returns, shipping, cost of goods and expense by role. A role moves to another account without touching history. | A business renames and recodes accounts. Following codes would split history; following roles does not. |
| A3 | Starter chart and localisation packs | available | A default chart, plus packs that carry a tax-filing code on each account. Indonesia first. | A new install should not start from an empty page, and a business that files tax should not map every line by hand. |
| A4 | Protected accounts | available | Accounts that carry a role cannot be deleted, and their type stays fixed. | Deleting one would break every posting that depends on it. |

## Journal entries

The ledger itself.

| ID | Feature | Status | What | Why |
|---|---|---|---|---|
| B1 | Manual entries with a balance check | available | Debits equal credits or the entry is refused, drafts included. | An unbalanced entry is the root of most wrong reports. |
| B2 | Draft and posted | available | A draft sits outside every report until a person posts it. | Lets a document be recorded now and reviewed later without touching the numbers. |
| B3 | Never edit, never delete | available | A posted entry is corrected by reversing it: every debit and credit swapped, at the original's own date, once. A reversal is never reversed. An entry from a document is reversed only by its document. | The period the mistake was in nets to zero, the trail stays, and an auditor can follow it. |
| B4 | Amend with a reason | available | Reverse the old entry, post the corrected one, link them, and record why. | A correction without a reason is a hole in the trail. |
| B5 | Document edits reverse and repost | available | Editing a document reverses what it posted and posts again at the document's date. Deleting reverses. | Reports never show a half-updated document, and a delete nets the books to zero. |
| B6 | Idempotency keys | available | Every entry carries a key made from its source. The same source never posts twice. | Retries, imports and sync must be safe to repeat. |
| B7 | Posting modes | available | Per kind of document: post by itself, or wait as a draft. | Some businesses want every entry reviewed; others want none touched. |
| B8 | Automation switch and baseline date | available | One switch for all automatic posting, and a date that keeps older documents out. | A business that adopts the ledger midway should not import its past by accident. |

## Journals from documents

Adapters that turn a host application's documents into entries.

| ID | Feature | Status | What | Why |
|---|---|---|---|---|
| C1 | Sales and sale returns | available | Revenue on the sale, tax and shipping split out, cost of goods when completed. A return reverses each part. The cost is given by the caller; working it out is the cost engine (stage 3). | The standard retail cycle, with tax payable and shipping kept out of revenue. |
| C2 | Purchases and purchase returns | available | A purchase posts when it is received, not when it is ordered. A return credits inventory. | An order is a promise, not stock. Inventory should show what is on the shelf. |
| C3 | Payments | available | Customer and supplier payments, and the returns of each, to cash or bank and to receivables or payables. | Keeps who owes whom correct without double entry by hand. |
| C4 | Expenses and deposits | available | A category names the account an expense debits or a deposit credits. | The category decides the ledger account, so the person at the till never picks one. |
| C5 | Cash drawer, till float and transfers | available | Opening balance, float, and transfers between accounts with their difference. | Cash that moves between drawers and banks must stay balanced. |
| C6 | Opening balances | available | A new cash or bank account posts its starting balance once, against an equity account. | Money has to be in the books on day one. |

## Cost of goods

What the stock cost, posted at the time of the sale.

| ID | Feature | Status | What | Why |
|---|---|---|---|---|
| D1 | Cost methods | available | Off, manual, moving average, or FIFO, chosen once. | Profit depends on the method. It is an accounting policy, so the business picks it. |
| D2 | Batch and serial costing | available | A batch or serial item costs what that batch or serial cost. | Two units of one product can cost different amounts. |
| D3 | Posted-cost snapshot | available | Each line keeps the cost it was posted at. A later change of product cost never restates an old sale. | Otherwise every sale looks wrong after the next purchase. |
| D4 | Recalculate a sale's cost | available | Reverses and reposts a sale's cost entry at the sale's own date. | A sale made before its product had a cost can be repaired without editing the sale. |
| D5 | Cost trace | available | For one sale: the goods, where each cost came from, linked expenses, and every entry it produced. | Answers "does this sale's cost and posting hold together?" in one place. |
| D6 | Oversold coverage | available | Units sold before the purchase that stocks them are priced at the time, then flagged for a person to cover. | Selling before receiving is common. Silent restating of past profit is not acceptable. |

## Tax

Tax kept out of revenue, reported by code.

| ID | Feature | Status | What | Why |
|---|---|---|---|---|
| E1 | Tax and shipping split | available | A second entry per sale moves tax to tax payable and shipping to its own account. | Revenue stays what the business earned. |
| E2 | Tax summary | available | Line tax added the same way the till prints it, so the report and the books agree. | Two tax figures in one system is a support call. |
| E3 | Tax-filing report | available | Balances grouped by the tax-filing code of the localisation pack. | Filing becomes a report, not a spreadsheet exercise. |

## Reports

Read from the books, so they cannot drift from them.

| ID | Feature | Status | What | Why |
|---|---|---|---|---|
| F1 | Trial balance | available | Posted entries by account, debit and credit, to a date. | The first check that the ledger holds together. |
| F2 | Profit and loss | available | Income less expenses for a period, year close excluded. | What the business earned. |
| F3 | Balance sheet | available | Every asset, liability and equity account with its balance on a date, zero included. | What the business owns and owes. |
| F4 | Business overview and profit per sale | available | A summary, and per sale: sales, cost of goods, linked costs, commission, net profit. | The owner's question is "did I make money on this?" |

## Ledger health

A checker that reads the books and says what is wrong in plain words.

| ID | Feature | Status | What | Why |
|---|---|---|---|---|
| G1 | Checks | available | Unbalanced entries, postings on headers, type mismatches, leftovers of deleted documents, inventory against stock, balances on the wrong side, sales posted at zero cost. | Each of these makes a report wrong without raising an error. |
| G2 | Coverage | available | Documents that should have an entry and have none. | A failed posting must not be a silent hole. |
| G3 | Preview before repair | available | A change runs inside a rolled-back transaction and its effect is shown per account. | The owner reads the effect before confirming. |
| G4 | Repair by correcting entry | available | Reclassify, reverse, recalculate, or leave to a person. Nothing is edited or deleted. | The trail stays complete. |
| G5 | Nightly check | available | Runs every night and keeps a summary the dashboard can show. | Problems are found before the accountant finds them. |
| G6 | Plain-language advisor | available | For each check: what is wrong, why it usually happens, what it does to the reports, what to do. English and Indonesian; wording lives in language files an accountant can review. | An owner who does not know accounting can act on it. |

## Periods

| ID | Feature | Status | What | Why |
|---|---|---|---|---|
| H1 | Year close | available | One balanced entry zeroing income and expenses into retained earnings, once per year. | The next year starts from a clean profit and loss. |

## Fixed assets

What the books show for equipment and buildings.

| ID | Feature | Status | What | Why |
|---|---|---|---|---|
| I1 | Asset lifecycle | available | Cost in service, construction in progress, transfer into service, payments, monthly depreciation, disposal with gain or loss. | Each step has one defined entry. |
| I2 | Idempotent depreciation | available | One charge per asset and month; a skipped month is caught up; posting twice does nothing. | Depreciation is run on a schedule and must survive reruns. |
| I3 | Bring existing assets in | available | An asset that predates the ledger is added once, against opening balance equity, with depreciation so far. | Adoption midway is the normal case. |

## Cash and bank

| ID | Feature | Status | What | Why |
|---|---|---|---|---|
| J1 | One ledger account per bank account | available | A bank or cash account, real or virtual, links to exactly one ledger account. | Two would split the journals from the reports. |
| J2 | Balance adjustments and transfers | available | Recorded as entries, with the difference of a transfer shown. | Money should never appear or disappear. |
| K1 | Bank reconciliation | available | Import a statement, auto-match, match or unmatch by hand, ignore a line, finish. | The bank is the outside witness to the books. |

## Data and sync

Leave any time, in a standard format.

| ID | Feature | Status | What | Why |
|---|---|---|---|---|
| L1 | Exchange format v1 | available | One JSON document for the whole ledger, with a schema, a worked example, a reference checker, and import and export (with a dry run) in the PHP engine. | Migration should never depend on a vendor. |
| L2 | Reference checker and trial balance | available | `node cli/oab.mjs validate` and `trial-balance`. | A file is checked before it is trusted. |
| L3 | CSV and plain-text ledger export | available | Accounts, entries and lines as CSV, and a plain-text ledger file. | Spreadsheets and plain-text accounting tools read them. |
| L4 | Two-way sync contract | available | Changes since a cursor, apply with a dry run, snapshot, health. Append-only data, so no merge of posted entries. | A host application and the engine keep one ledger. |
| L5 | Conformance fixtures | available | Source document in, exact entries out, shared by every implementation. | Two codebases stay one behaviour. |

## AI

Built to be driven by an assistant, safely.

| ID | Feature | Status | What | Why |
|---|---|---|---|---|
| N1 | Agent contract | available | A short system prompt any assistant can adopt: draft only, decimal strings, idempotency keys, cite the source line. | The same rules for Hermes, Claude, ChatGPT or a local model. |
| N2 | Prompt pack | available | Copy-ready prompts: set up a chart, draft entries from a bank statement, explain a health report, close a month, reconcile, migrate, export, report an issue. | So nobody has to learn prompt writing to use the ledger. |
| N3 | Hermes skill | available | A ready skill file for Hermes that loads the contract and the prompts. | One copy and the agent knows the ledger. |
| N4 | Approval queue | available | An assistant proposes; a person approves. States pending, approved, executed, failed, rejected, expired. Same key and content returns the same proposal. | Nothing that moves money happens before a person decides. |
| N5 | Agent tools | available | Read tools (accounts, trial balance, health) and a propose tool, over a standard tool protocol. | Assistants work on live data, not pasted files. |

## Multi-company

Optional. Several companies in one installation, each with its own books, viewable together.

| ID | Feature | Status | What | Why |
|---|---|---|---|---|
| M1 | Companies in one ledger | available | Each company has its own accounts, roles, entries, keys, posting modes and year close. An entry never spans two companies. A new ledger has one company, so single-company files and code are unchanged. | Legal entities need separate books that balance on their own, and one installation to run them. |
| M2 | Group chart and chart mapping | available | A group chart, and a mapping from each company's accounts to group accounts (many to one, same type, several named schemes). A coverage report lists balances that have no mapping. | Companies keep their own charts. The owner still gets one combined language. |
| M3 | Consolidated and filtered views | available | Combine posted entries of the chosen companies by group account, with per-company columns, filters (companies, period, group branch, account type, mapped or not) and drill-down to the entry. | The group figure is only useful if every number can be traced. |
| M4 | Intercompany and elimination | available | Two linked entries, one in each company, posted to intercompany roles. Consolidation eliminates the linked balances. A check lists links whose two sides disagree. | Otherwise the group counts internal sales and loans as real. |
| M5 | Currency translation | available | A rate table. Closing rate for assets and liabilities, average for income and expense, historical for equity, with the difference in a translation account. No rate for the period: refused. | Companies in different currencies cannot be added up without a stated rate. |
| M6 | Multi-company exchange | available | Optional keys for companies, group accounts, mappings and rates, still format version 1. One company exports on its own, or the whole installation. | A company must be able to leave on its own. |

## Later

Not designed in detail yet.

| ID | Feature | Status | What | Why |
|---|---|---|---|---|
| O1 | Budgets | planned | Budget by account and period against actuals. | Needs a person: the budget rules (periods, rollover, variance) are an owner decision and the source has the table design only, no behaviour to convert. |
| O2 | Connectors | planned | Push to hosted accounting products. | Needs credentials: a connector talks to a hosted accounting product and needs an account and keys. The engine makes no network calls, so this stays outside the core. |
