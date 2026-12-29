# Open Accounting Block

[![Release](https://img.shields.io/github/v/release/fentonmartin/open-accounting-block?style=flat-square&color=111111)](https://github.com/fentonmartin/open-accounting-block/releases)
[![License: MIT](https://img.shields.io/badge/license-MIT-111111?style=flat-square)](LICENSE)
[![CI](https://github.com/fentonmartin/open-accounting-block/actions/workflows/test.yml/badge.svg)](https://github.com/fentonmartin/open-accounting-block/actions/workflows/test.yml)
![PHP](https://img.shields.io/badge/php-%3E%3D8.1-777BB4?style=flat-square&logo=php&logoColor=white)
![Node](https://img.shields.io/badge/node-%3E%3D18-339933?style=flat-square&logo=node.js&logoColor=white)
![Dependencies](https://img.shields.io/badge/runtime-no%20dependencies-brightgreen?style=flat-square)
![Status](https://img.shields.io/badge/status-early-orange?style=flat-square)
[![Docs](https://img.shields.io/badge/docs-fen.my.id%2Fopen--accounting--block-111111?style=flat-square)](https://fen.my.id/open-accounting-block/)

A small, exact double-entry ledger designed for **small businesses and the developers behind them**: run it on your own computer or on ordinary hosting, hand it to an AI assistant safely, and take your books with you in one standard file. No account, no cloud, no lock-in.

**Docs:** https://fen.my.id/open-accounting-block/

![Open Accounting Block](docs/screenshot.png)

Part of **open-\***, a collection of free, open source tools by Fenton Martin. Use, modify and share them under the [MIT License](LICENSE).

> A posted entry is never edited or deleted, only reversed. Money is an exact decimal string. The same source never posts twice. An assistant proposes; a person posts.

## Status

Early. The core engine works and is tested. Cost of goods, tax, document adapters, full reports, the health checker, fixed assets, bank reconciliation and sync are specified and **not built yet**. Every feature is marked `available` or `planned` in [spec/features.md](spec/features.md) and on the [features page](https://fen.my.id/open-accounting-block/features.html). A feature is marked available only when a test in this repository proves it.

## What it does

1. **Keeps the books.** A chart of accounts, journal entries in draft or posted state, and a trial balance that counts posted entries only.
2. **Corrects without erasing.** A mistake is answered by a reversal at the original date, or an amendment that records why. Nothing is edited in place, so the trail is complete.
3. **Moves anywhere.** The whole ledger leaves as one JSON file, with a schema and a checker, and comes back in with a dry run first.

## Features

- **Accounts and roles.** Five account types, header and posting accounts, children that keep their parent's type. The engine finds *cash*, *receivable*, *revenue* and the others by role, not by code, so renaming an account never splits history.
- **Drafts and posting.** A draft is outside every report until a person posts it. Every entry must balance, drafts included.
- **Reversal and amendment.** Reverse once, at the entry's own date. Amend with a required reason. An entry a document produced is corrected on its document.
- **Idempotent keys.** Every entry has a key made from its source. The same key and content is `unchanged`, a draft is `replaced`, a posted entry that differs is a conflict, never a merge.
- **Exact money.** Decimal strings in, integers of millionths inside. No floats, ever. Amounts beyond 64-bit are refused.
- **Exchange format v1.** A JSON schema, a worked example, a reference checker (`oab validate`) and import and export with a dry run.
- **Conformance cases.** Twenty behaviours written as data that any implementation can run, so two systems that pass them post the same books.
- **AI pack.** A ten-rule agent contract, a Hermes skill and eleven prompts that work today against an exchange file.
- **Profit per sale and a business overview.** `SaleProfit::figures()` gives one sale's sales, cost of goods, gross profit, linked costs, commission and net profit from the books, so the sales add up to the profit and loss. `BusinessOverview::overview()` gives a period's totals against the period before, the top accounts, twelve months and the balances.
- **Bank and cash accounts.** `Ledger::bankAccounts()` ties each bank or cash account (real or a pocket inside one) to exactly one ledger account, sets balances with a recorded reason, moves money with the difference shown, and refuses a negative balance unless the setting allows it.
- **CSV and plain-text export.** `exportCsv()` and `importCsv()` move a company's accounts, entries and lines through three CSV files and back unchanged; `exportText()` writes a plain-text ledger for plain-text accounting tools.
- **Sync.** `Ledger::sync()` exchanges entries with another side by cursor: repeat-safe, no echo, conflicts stop the batch, a dry run first. A small HTTP handler (`php/public/sync.php`) is off until you set a shared secret.
- **Web app (read-only first slice).** `php/public/api.php` answers accounts, trial balance, profit and loss, balance sheet, health and one entry as JSON, per company, with one shared token (`OAB_API_TOKEN`; off when unset). `php/public/index.html` is the page that shows them, in the documentation look with dark/light and EN/ID. Run it with `OAB_API_TOKEN=... OAB_API_DB=ledger.sqlite php -S 127.0.0.1:8081 -t php/public php/public/router.php`.
- **Agent tools.** `php/bin/oab-tools` speaks JSON-RPC over stdio (Model Context Protocol shape) with five tools: list accounts, trial balance, health, get entry, and propose entry into the approval queue. No tool can post or reverse. See [spec/agent-tools.md](spec/agent-tools.md).
- **Approval queue.** `Ledger::approvals()` holds what an assistant proposes. The engine checks each entry and writes the preview itself; a person approves, rejects or lets it expire; an approved entry enters as a draft unless the approver posts. One decision wins, and the same key returns the same proposal.
- **Bank reconciliation.** `Ledger::reconciliation()` imports a statement (rows or CSV), auto-matches lines to entries by amount and date window, lets you match, unmatch or ignore by hand, and finishes with a difference report. It never posts.
- **Fixed assets.** `Assets::entries()` and `Assets::depreciate()` post an asset's life: bought in service, built in stages, paid, depreciated once a month (straight line or none, skipped months caught up), added from before the books, and disposed of with a gain or loss.
- **Ledger health (structural checks).** `Ledger::health()` reads the books and lists unbalanced entries, lines on missing accounts, postings on header accounts, type mismatches, postings left by deleted documents and balances on the wrong side, each with a severity and a fix kind. Given facts from the host it also compares inventory with the stock, names sources that should not touch inventory, lists sales posted below their cost, and lists documents that have no entry. It never changes a book.
- **Plain-language advisor and nightly check.** `Ledger::advice('en'|'id')` explains each health finding in four short answers (what, why, effect on reports, what to do) with a traffic light and the amount involved; `Ledger::healthNightly()` stores a summary the dashboard can show. The wording is in `php/lang/{en,id}/advice.php`.
- **Preview and repair.** `Ledger::preview()` shows the effect of a change per account and takes it back; `Repair::reclassify()` and `Repair::reverse()` correct by new entries at the original date, and repeating one does nothing.
- **Year close.** `YearClose::close()` zeroes a year's income and expenses into retained earnings with one entry, once per year; profit and loss and the tax-filing totals leave it out, the balance sheet keeps it.
- **Several companies.** One installation holds the books of several companies, each with its own chart, roles and keys. A group chart and a mapping give a consolidated trial balance, profit and loss and balance sheet with intercompany elimination and currency translation, computed as a report that never writes to a company's books.
- **One folder, one data file.** PHP and SQLite, no queue, no service, no build step.

Planned and not built: document adapters (expense, deposit, transfer), cost methods, tax split, full reports, the ledger health checker, year close, fixed assets, bank reconciliation, CSV and plain-text export, sync service, agent tools and approval queue. Details in [spec/features.md](spec/features.md).

## Quick start

Needs PHP 8.1 or newer with `pdo_sqlite` for the engine, and Node 18 or newer for the checker.

```bash
git clone https://github.com/fentonmartin/open-accounting-block.git
cd open-accounting-block
php php/tests/conformance.php      # every behaviour, all must pass
php php/tests/host-runner.php      # the document suite through the reference host runner
node cli/oab.mjs validate spec/fixtures/minimal-shop.json
node cli/oab.mjs trial-balance spec/fixtures/minimal-shop.json
```

Use the engine from your own PHP code. One file is the whole database; leave the argument out for a throwaway in-memory ledger.

```php
require 'php/src/LedgerException.php';
require 'php/src/Money.php';
require 'php/src/Companies.php';
require 'php/src/PostingPolicy.php';
require 'php/src/ChartMaps.php';
require 'php/src/Rates.php';
require 'php/src/Consolidation.php';
require 'php/src/Exchange.php';
require 'php/src/Tables.php';
require 'php/src/Documents.php';
require 'php/src/Sale.php';
require 'php/src/Purchase.php';
require 'php/src/Payment.php';
require 'php/src/Cash.php';
require 'php/src/Tax.php';
require 'php/src/Reports.php';
require 'php/src/SaleProfit.php';
require 'php/src/BusinessOverview.php';
require 'php/src/YearClose.php';
require 'php/src/Costing/MovingAverage.php';
require 'php/src/Costing/Fifo.php';
require 'php/src/Costing/BatchSerial.php';
require 'php/src/Costing/PostedCost.php';
require 'php/src/Costing/Oversold.php';
require 'php/src/Costing/Trace.php';
require 'php/src/Costing/CostMethod.php';
require 'php/src/CompanyBooks.php';
require 'php/src/Ledger.php';

$ledger = new OpenAccountingBlock\Ledger('sqlite:books.sqlite');
$ledger->addAccount(['id' => 'a-1010', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset', 'role' => 'cash']);
$ledger->addAccount(['id' => 'a-3100', 'code' => '3100', 'name' => 'Owner Capital', 'type' => 'equity', 'role' => 'equity']);

$ledger->record([
    'key' => 'manual:1:1', 'date' => '2026-01-02',
    'lines' => [
        ['account' => 'a-1010', 'debit' => '1000.00', 'credit' => '0'],
        ['account' => 'a-3100', 'debit' => '0', 'credit' => '1000.00'],
    ],
]);   // run it twice: the second time says "unchanged"

print_r($ledger->trialBalance());
```

Every method, every refusal code and a worked correction are in the [API reference](https://fen.my.id/open-accounting-block/reference.html).

## Command line

The checker works on any exchange file, whichever system made it. Node 18 or newer, no install step.

```bash
node cli/oab.mjs validate file.json                              # exit 0 = safe to import, 1 = errors listed
node cli/oab.mjs trial-balance file.json --as-of 2026-01-31      # posted entries only
```

## Use it with an AI

Paste [ai/agent-contract.md](ai/agent-contract.md) into any assistant, attach an exchange file, and pick a prompt from [ai/prompts/](ai/prompts/): set up a chart, draft entries from a bank statement, explain a health report, close a month, reconcile, migrate, verify an export, report an issue. For Hermes, copy [ai/hermes-skill/SKILL.md](ai/hermes-skill/SKILL.md) into your skills folder. The assistant writes drafts only; check its file with `oab validate`, then a person posts. Copy-ready versions are on the [AI page](https://fen.my.id/open-accounting-block/ai.html).

## Documentation

| Document | Covers |
|---|---|
| [Overview](https://fen.my.id/open-accounting-block/) | What it is, why, and what works today |
| [How it works](https://fen.my.id/open-accounting-block/how-it-works.html) | Double entry in plain words, drafts, reversal, roles, keys |
| [Features](https://fen.my.id/open-accounting-block/features.html) | Every feature, why it exists, available or planned |
| [Use cases](https://fen.my.id/open-accounting-block/use-cases.html) | A shop, a bookkeeper, a bank statement, a migration, a sync, an audit, two companies in one view |
| [Install](https://fen.my.id/open-accounting-block/install.html) | What runs today, planned targets, backup and update |
| [API reference](https://fen.my.id/open-accounting-block/reference.html) | Every method and refusal code of the PHP engine |
| [Data and sync](https://fen.my.id/open-accounting-block/data.html) | Exchange format, export, migration, sync contract |
| [Conformance](https://fen.my.id/open-accounting-block/conformance.html) | Prove a host ledger posts the same books: document suite, reference runner |
| [AI](https://fen.my.id/open-accounting-block/ai.html) | Agent contract, Hermes skill, prompts |
| [Support](https://fen.my.id/open-accounting-block/support.html) | How to report an issue, FAQ |
| [spec/](spec/) | Concepts, exchange format, sync, conformance cases, JSON schema |

## Development

Plain PHP, plain JavaScript modules, plain HTML and CSS. No framework, no bundler, no runtime dependencies. The docs site is built by one script with no packages.

```bash
npm test               # node:test, Node 18+: checker, docs, repository rules, and the PHP engine when PHP is installed
npm run test:php       # the PHP unit tests and the conformance cases only
npm run build:docs     # rebuild docs/ from docs-src/, spec/features.json and ai/
npm run serve:docs     # the site on http://localhost:8080
```

A change to a posting rule starts as a conformance case, watched failing, then the code. See [CONTRIBUTING.md](CONTRIBUTING.md) and [AGENTS.md](AGENTS.md).

## How it is organised

```
php/src/               Money.php (exact money), Ledger.php (the engine), PostingPolicy.php (posting modes and the switch), Companies.php (companies and the schema upgrade), Health.php (structural health checks), Repair.php (preview and repair), Assets.php (fixed assets), CompanyBooks.php (one company's books), ChartMaps.php (group chart and mapping), Consolidation.php (consolidated trial balance; the consolidated statements are in Reports.php), Exchange.php (export and import of the whole installation), Tables.php (CSV and plain-text export), Sync.php (sync service), Rates.php (translation rates), Tax.php (tax summary and tax-filing report), Reports.php (profit and loss, balance sheet), SaleProfit.php (profit per sale), BusinessOverview.php (the owner's summary), YearClose.php (year close), Documents.php (replace and delete by document), Sale.php (sale and sale return entries), Purchase.php (purchase and purchase return entries), Payment.php (the four payment kinds), Cash.php (expenses, deposits, opening balances, float, transfers), Costing/MovingAverage.php (moving average cost), Costing/Fifo.php (FIFO layers), Costing/BatchSerial.php (batch and serial cost), Costing/PostedCost.php (posted-cost snapshot and recalculate), Costing/Oversold.php (oversold flag and cover), Costing/Trace.php (cost trace), LedgerException.php
php/tests/             unit.php, conformance.php, host-runner.php
spec/                  concepts, exchange format, sync, features, schema, fixtures, conformance cases
src/, cli/             reference checker and trial balance for exchange files (JavaScript)
ai/                    agent contract, Hermes skill, prompts
docs-src/, docs/       the documentation site: sources and the built output served by GitHub Pages
scripts/               build-docs.mjs, serve-docs.mjs
test/                  node:test suites
fonts/                 Plus Jakarta Sans and Inter (SIL OFL 1.1, from Fontsource), under docs/fonts
```

## Roadmap

| Step | Scope | Status |
|---|---|---|
| 0 | Specification, exchange format, checker, AI pack, docs | Done |
| 1 | Core engine, import and export, conformance cases | Done |
| 2 | Document adapters, cost of goods, tax | Planned |
| 3 | Reports, ledger health, year close | Planned |
| 4 | Fixed assets, cash and bank, reconciliation | Planned |
| 5 | Sync service, CSV and plain-text export | Built |
| 6 | Agent tools and approval queue | Planned |

## Non-goals

No tax or legal advice. No payroll. No invoicing front end in the first releases. No merging of posted entries between systems.

## Safety

No credentials, tokens or personal data belong in this repository, in an issue, or in a fixture. All sample data is synthetic. Report security problems privately, see [SECURITY.md](SECURITY.md). This software is provided as is; where a rule depends on policy (cost method, tax-inclusive prices, what to capitalise) your accountant decides.

## License

Released under the [MIT License](LICENSE). Third-party notices are in [NOTICE.md](NOTICE.md).
