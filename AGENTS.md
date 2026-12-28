# AGENTS.md

Guidance for AI coding agents and automated tools working in this repository. Human contributors can read it too.

## What this project is

A small double-entry ledger: concepts, an exchange format (JSON), a checker, the core engine in PHP (`php/`), conformance cases, an AI pack (agent contract, Hermes skill, prompts), and a static documentation site. Document adapters, cost of goods, tax, full reports, health, assets, reconciliation and sync are planned.

## Commands

| Task | Command |
|------|---------|
| Run all tests | `npm test` (runs the PHP tests too when PHP with `pdo_sqlite` is installed) |
| PHP engine tests only | `npm run test:php` |
| Check an exchange file | `node cli/oab.mjs validate file.json` |
| Trial balance | `node cli/oab.mjs trial-balance file.json [--as-of YYYY-MM-DD]` |
| Rebuild the docs site | `npm run build:docs` |
| Serve the docs locally | `npm run serve:docs` (http://localhost:8080) |

## Layout

```
spec/                 concepts.md, exchange-format.md, sync.md, features.json (source), features.md (generated), schema/, fixtures/
php/src/              Money.php (exact money), Ledger.php (the engine), LedgerException.php
php/tests/            unit.php, conformance.php (runs spec/conformance/cases)
spec/conformance/     cases/*.json and README.md: behaviours any implementation must reproduce
src/                  decimal.js (exact money), validate.js (checker), report.js (trial balance)
cli/oab.mjs           command line
ai/                   agent-contract.md, hermes-skill/SKILL.md, prompts/*.md (front matter: title, use, needs)
docs-src/             layout.html, pages.json, pages/*.html (fragments)
docs/                 built site served by GitHub Pages; assets/ and fonts/ are hand-kept, *.html and downloads/ are generated
scripts/              build-docs.mjs, serve-docs.mjs
test/                 node:test suites
```

## Constraints

- Plain JavaScript modules, plain HTML and CSS. No frameworks, no bundler, no runtime dependencies.
- English only for code, comments, docs, prompts and site text.
- Money is a decimal string and arithmetic is exact: BigInt in JavaScript, integers of millionths in PHP. Never a float. The PHP engine refuses amounts beyond 64-bit.
- Error codes are shared with the conformance cases. Adding or renaming one changes `spec/conformance/README.md`, `test/php.test.mjs` and the cases in the same commit.
- The docs site loads no third-party scripts and makes no network calls beyond its own files. Keep the Content-Security-Policy in `docs-src/layout.html` strict. No inline script or style.
- Never edit generated files by hand: `docs/*.html`, `docs/downloads/`, `spec/features.md`. Edit the source and run `npm run build:docs`. A test fails when the built output is stale.
- The footer is the same on every page and the same as the other tools of this collection: Open source title, MIT line, GitHub link, owner, version. The version comes from `package.json`.
- Claims must match the code. A feature is `available` only when it works in this repository today. Everything else is `planned`.
- No identity in the repository beyond the standard footer and licence lines: no company brands, other domains, phone numbers, real names of customers, or secrets. A test scans for these. Sample data is synthetic.
- A change to a posting rule changes the conformance case first (watch it fail), then the code. The PHP engine must not decide a rule that is not in `spec/`.

## Before you change code

1. Read the module you will touch and its test.
2. Make the smallest change that solves the problem.
3. Run `npm run build:docs` if you touched docs, features or the AI pack, then `npm test`. Every test must pass.
4. Open the site (`npm run serve:docs`) in a browser if you touched docs or styles: console clean, both themes, a narrow screen.
5. If user-facing behaviour changes, update `README.md`, the relevant `spec/` page, and `CHANGELOG.md`.

## Do not

- Do not add tracking, telemetry or remote calls.
- Do not add a dependency to save a few lines of code.
- Do not make an assistant able to post an entry. AI output is a draft.
- Do not commit exports of real ledgers, bank statements, or secrets.
- Do not change the licence.
