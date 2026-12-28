# open-accounting-block

> A small, exact double-entry ledger you can run anywhere, hand to an AI safely, and export in a standard format.

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![Status](https://img.shields.io/badge/status-early-orange)](#status)
[![Tests](https://github.com/fentonmartin/open-accounting-block/actions/workflows/test.yml/badge.svg)](https://github.com/fentonmartin/open-accounting-block/actions/workflows/test.yml)
[![Last commit](https://img.shields.io/github/last-commit/fentonmartin/open-accounting-block)](https://github.com/fentonmartin/open-accounting-block/commits/main)

## Status

Early. The core engine works and is tested: accounts and roles, drafts and posted entries, reversal and amendment, idempotent keys, trial balance, and import and export of the exchange format. Around it are the exchange format, a reference checker, the AI pack and the documentation site. Cost of goods, tax, document adapters, full reports, the health checker, assets, reconciliation and sync are not built. Every feature is marked `available` or `planned` in [spec/features.md](spec/features.md).

## Purpose

Small businesses need books they can trust, and they need to be able to leave. This project defines a double-entry ledger with the parts a small business uses (chart of accounts, journal entries, entries from sales, purchases and payments, cost of goods, tax, reports, fixed assets, bank reconciliation, and a checker that explains problems in plain words) and one standard file to move it anywhere.

It is built to sit behind another application, for example a point of sale, or to run alone. It stays small: one folder, one data file, no build step, no external service.

The rules come from running a live ledger: a posted entry is never edited or deleted, only reversed; money is an exact decimal string; the same source never posts twice; an assistant proposes and a person posts.

## What is in this repository

| Path | Holds |
|---|---|
| [spec/](spec/) | Concepts, the exchange format, sync, the feature list, the JSON schema, a worked example |
| [php/](php/) | The core engine: PHP 8.1 or newer, PDO with SQLite, no other dependency |
| [src/](src/), [cli/](cli/) | Reference checker and trial balance for exchange files. Plain JavaScript, no dependencies |
| [spec/conformance/](spec/conformance/) | Cases any implementation can run to prove it posts the same books |
| [ai/](ai/) | Agent contract, Hermes skill, nine ready prompts |
| [docs-src/](docs-src/), [docs/](docs/) | Source and built output of the documentation site (GitHub Pages) |
| [test/](test/) | Tests for the checker, the fixture, the docs and the repository rules |

## Quick start

Needs Node 18 or newer for the checker, and PHP 8.1 or newer with `pdo_sqlite` for the engine.

```
git clone https://github.com/fentonmartin/open-accounting-block.git
cd open-accounting-block
npm test
node cli/oab.mjs validate spec/fixtures/minimal-shop.json
node cli/oab.mjs trial-balance spec/fixtures/minimal-shop.json
php php/tests/conformance.php
```

## Documentation

The site is static and lives in `docs/`: features and why each exists, use cases, install, data and sync, AI, and how to report an issue. Read it at https://fen.my.id/open-accounting-block/ or locally with `npm run serve:docs`. After changing `docs-src/`, `spec/features.json` or `ai/`, run `npm run build:docs`.

## Use it with an AI

Paste [ai/agent-contract.md](ai/agent-contract.md) into any assistant, attach an exchange file, pick a prompt from [ai/prompts/](ai/prompts/). For Hermes, copy [ai/hermes-skill/SKILL.md](ai/hermes-skill/SKILL.md) into your skills folder. The assistant writes drafts only; a person posts.

## Roadmap

| Step | Scope | Status |
|---|---|---|
| 0 | Specification, exchange format, checker, AI pack, docs | Done |
| 1 | Core engine: accounts, entries, reversal, idempotency, trial balance, import and export, conformance cases | Done |
| 2 | Document adapters, cost of goods, tax | Planned |
| 3 | Reports, ledger health, year close | Planned |
| 4 | Fixed assets, cash and bank, reconciliation | Planned |
| 5 | Sync service, CSV and plain-text export | Planned |
| 6 | Agent tools and approval queue | Planned |

## Non-goals

No tax or legal advice. No payroll. No invoicing front end in the first releases. No merging of posted entries between systems.

## Safety

No credentials, tokens or personal data belong in this repository, in an issue, or in a fixture. All sample data is synthetic. Report security problems privately, see [SECURITY.md](SECURITY.md).

## License

Released under the [MIT License](LICENSE). Third-party notices are in [NOTICE.md](NOTICE.md).
