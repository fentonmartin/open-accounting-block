# open-accounting-block

> A small, exact double-entry ledger you can run anywhere, hand to an AI safely, and export in a standard format.

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![Status](https://img.shields.io/badge/status-specification-orange)](#status)
[![Tests](https://github.com/fentonmartin/open-accounting-block/actions/workflows/test.yml/badge.svg)](https://github.com/fentonmartin/open-accounting-block/actions/workflows/test.yml)
[![Last commit](https://img.shields.io/github/last-commit/fentonmartin/open-accounting-block)](https://github.com/fentonmartin/open-accounting-block/commits/main)

## Status

Specification phase. The ledger engine is not released. What exists and works today is the exchange format, a reference checker, the AI pack and the documentation site. Every feature is marked `available` or `planned` in [spec/features.md](spec/features.md).

## Purpose

Small businesses need books they can trust, and they need to be able to leave. This project defines a double-entry ledger with the parts a small business uses (chart of accounts, journal entries, entries from sales, purchases and payments, cost of goods, tax, reports, fixed assets, bank reconciliation, and a checker that explains problems in plain words) and one standard file to move it anywhere.

It is built to sit behind another application, for example a point of sale, or to run alone. It stays small: one folder, one data file, no build step, no external service.

The rules come from running a live ledger: a posted entry is never edited or deleted, only reversed; money is an exact decimal string; the same source never posts twice; an assistant proposes and a person posts.

## What is in this repository

| Path | Holds |
|---|---|
| [spec/](spec/) | Concepts, the exchange format, sync, the feature list, the JSON schema, a worked example |
| [src/](src/), [cli/](cli/) | Reference checker and trial balance. Plain JavaScript, no dependencies |
| [ai/](ai/) | Agent contract, Hermes skill, nine ready prompts |
| [docs-src/](docs-src/), [docs/](docs/) | Source and built output of the documentation site (GitHub Pages) |
| [test/](test/) | Tests for the checker, the fixture, the docs and the repository rules |

## Quick start

Needs Node 18 or newer.

```
git clone https://github.com/fentonmartin/open-accounting-block.git
cd open-accounting-block
npm test
node cli/oab.mjs validate spec/fixtures/minimal-shop.json
node cli/oab.mjs trial-balance spec/fixtures/minimal-shop.json
```

## Documentation

The site is static and lives in `docs/`: features and why each exists, use cases, install, data and sync, AI, and how to report an issue. Read it at https://fentonmartin.github.io/open-accounting-block/ once GitHub Pages is enabled for the `docs/` folder, or locally with `npm run serve:docs`. After changing `docs-src/`, `spec/features.json` or `ai/`, run `npm run build:docs`.

## Use it with an AI

Paste [ai/agent-contract.md](ai/agent-contract.md) into any assistant, attach an exchange file, pick a prompt from [ai/prompts/](ai/prompts/). For Hermes, copy [ai/hermes-skill/SKILL.md](ai/hermes-skill/SKILL.md) into your skills folder. The assistant writes drafts only; a person posts.

## Roadmap

| Step | Scope | Status |
|---|---|---|
| 0 | Specification, exchange format, checker, AI pack, docs | Done |
| 1 | Core engine: accounts, entries, reversal, idempotency, trial balance, conformance fixtures | Planned |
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
