# Exchange format, version 1

One JSON document that holds a complete ledger. It is how data leaves any implementation (export, backup, migration) and how it enters another (import, sync). Plain JSON, no vendor extensions required, readable by anything.

The machine-readable structure is `spec/schema/exchange-1.schema.json`. Rules a schema cannot express (balance, reversals, header accounts) are checked by the reference checker: `node cli/oab.mjs validate file.json`. A worked example is `spec/fixtures/minimal-shop.json`.

## Top level

| Key | Type | Meaning |
|---|---|---|
| `format` | string | Always `"open-accounting-block"` |
| `version` | integer | `1`. Changes only for a breaking change |
| `currency` | string | Three-letter code, for example `"IDR"` |
| `meta` | object, optional | `generator`, `generated_at`, `origin`, `note` |
| `accounts` | array | The chart of accounts |
| `journals` | array | Journal entries, drafts included |

Unknown keys are kept and ignored, so a later version can add collections (taxes, assets, bank statements) without breaking an older reader. A reader that does not know a key must not fail because of it.

## Account

| Key | Meaning |
|---|---|
| `id` | Stable identity. Never reused |
| `code` | What people read. Unique. May change between exports |
| `name` | Display name |
| `type` | `asset`, `liability`, `equity`, `income`, `expense` |
| `posting` | `true` for an account entries post to, `false` for a header |
| `parent` | Parent account `id`. Same type as the child |
| `role` | Optional engine role (`cash`, `receivable`, ...). One account per role |
| `active` | Optional. Default true |
| `tax_code` | Optional tax-filing code of a localisation pack |

## Journal entry

| Key | Meaning |
|---|---|
| `id` | Stable identity |
| `key` | Idempotency key `<kind>:<source id>:<revision>` (unique). Import and sync use it to avoid duplicates |
| `date` | `YYYY-MM-DD`, a real date, in the business's local calendar |
| `status` | `draft` or `posted` |
| `memo`, `reference` | Optional text |
| `source` | Optional `{ kind, id, revision }`: the document that produced the entry |
| `reverses` | Optional `id` of the posted entry this one reverses |
| `amends`, `amend_reason` | Optional, on the corrected entry of an amendment |
| `origin` | Optional id of the system that created it |
| `created_at`, `updated_at` | Optional UTC timestamps |
| `lines` | Two or more lines |

## Line

| Key | Meaning |
|---|---|
| `account` | Account `id` |
| `debit`, `credit` | Decimal strings. Exactly one is non-zero. Never negative |
| `memo` | Optional |

## What the checker enforces

Errors (the file is unsafe to import):

- wrong `format`, `version`, or `currency`;
- duplicate account `id` or `code`, a role carried by two accounts, an unknown or looping `parent`, a child whose type differs from its parent;
- duplicate journal `id` or `key`, an impossible date, an unknown status;
- fewer than two lines, an unknown account, a non-decimal amount, a negative amount, a line that is not exactly one of debit or credit;
- an entry whose debits do not equal its credits (drafts too);
- a posted line on a header account;
- a reversal that points to nothing, that is a draft, that reverses a reversal, or that does not mirror the entry it reverses.

Warnings (worth a look): a posted line on an inactive account; an entry reversed more than once.

## Reports from the file

A trial balance counts posted entries only; drafts never count. `node cli/oab.mjs trial-balance file.json --as-of 2026-01-31` prints it.

## Other standard formats

The same data can leave as CSV (accounts, entries, lines) and as plain-text ledger formats. Those exporters belong to the implementation phase and are listed in [features.md](features.md).

## Versioning

Adding an optional key or a new top-level collection is not a version change. Renaming or removing a key, or changing what a value means, bumps `version`, and the old version stays documented here.
