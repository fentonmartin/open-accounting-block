# Multi-company

Status: the core (companies, scoped books, per-company codes, roles, keys and posting modes, in-place upgrade, group chart and mapping, and the consolidated trial balance, intercompany links with elimination, currency translation, and the exchange format) is built. It is optional: a single-company ledger keeps working exactly as it does today, and every file and case written for one company stays valid.

## What it is for

One installation holds the books of several companies (legal entities, branches that keep their own books, or separate businesses of one owner). Each company keeps its own chart of accounts. The owner can also see them **together**, filtered by company, by period, or by a shared group chart, without copying data between systems.

## Options considered

| Option | How | Good | Bad |
|---|---|---|---|
| A. One database per company | Each company is its own ledger file. A consolidation ledger imports exports of the others | Strongest isolation. Trivial backup of one company. Nothing new in the engine | No live combined view. Filters across companies need a second system. Drift between exports |
| **B. One database, a company on every row** | `companies` table; accounts and entries belong to one company; reports take a company scope | Live combined view and filters. One file to install and back up. Same engine rules per company. Fits shared hosting | Isolation is enforced by the engine's scope, so every query must be scoped (covered by tests) |
| C. One company, with the company as a segment on each line | A dimension tag on entry lines | Simplest to add | Not proper for legal entities: balances are not per entity, there are no separate statutory books, and each entity cannot close its year on its own |

**Recommendation: B**, with a **group chart** that company accounts map onto, and consolidation computed as a **report**, never posted into any company's books. A remains available for free, because every company can be exported on its own.

## The model

1. **Company.** `id`, `name`, `currency` (its books are kept in this currency), `active`. A new ledger has one company, `default`, so older code and files are unchanged.
2. **Isolation rule.** An entry belongs to exactly one company, and **balances within that company**. An entry never spans two companies. Account codes, roles and entry keys are unique **per company**, not globally. Each company has its own roles (its own cash account, its own receivable), its own posting modes, its own year close.
3. **Group chart.** A separate chart of **group accounts** (code, name, type) that expresses the owner's combined view. It belongs to the installation, not to a company.
4. **Mapping (the equivalence of charts).** `chart_maps` rows say: *this company's account maps to this group account*. Many company accounts may map to one group account; one company account maps to at most one group account in a given scheme. A mapping needs the same type (an expense never maps to an asset). Several named **schemes** may coexist (for example `group`, and a tax-filing scheme), which generalises the existing tax-filing code.
5. **Coverage.** A report of company accounts that carry a balance but have no mapping. Consolidation refuses to present a combined figure as complete while any exist, unless the caller asks for an explicit `Unmapped` line.
6. **Intercompany.** A transaction between two companies is **two entries**, one in each company, linked by an `intercompany` id and posted to intercompany roles (`ic_receivable`, `ic_payable`, plus income and expense accounts as the policy needs). The two sides must agree; a check lists links that do not.
7. **Consolidation (a report).** Combine posted entries of the selected companies, translate if currencies differ, map to group accounts, **eliminate intercompany** (the linked balances and, where used, the linked income and expense), and show per-company columns plus the combined total. Every combined number can be drilled down to company, account and entry.
8. **Currency.** Each company keeps its books in its own currency. Translation to the group currency uses a rate table: closing rate for assets and liabilities, average rate for income and expense, historical rate for equity. The difference goes to a translation-difference equity account. Different currencies without rates for the period: refused, never guessed.

   *As built:* `setRate()` stores `(from, to, kind, date, rate)`. A translated report needs `as_of` and `group_currency`. Closing and average rates must carry exactly the `as_of` date; the historical rate is the latest on or before it; rates are never inverted or interpolated. Only the kinds a company's accounts need are required. A rate has up to six decimals; the net of each company account is multiplied once and rounded half away from zero (exact integer arithmetic on millionths). The difference between the translated lines and zero is shown as a row of equity (code `CTA`, option `translation_account`), per company, and hidden when a type or branch filter would make it misleading. Intercompany links are matched in each company's own currency, so a link across currencies is reported as a mismatch rather than eliminated.
9. **Filters.** Company set, period, group account or branch of the group chart, account type, mapped or unmapped, intercompany included or eliminated.

## What stays the same

- Drafts, posting, reversal, amendment, keys, exact money and every refusal code work per company, unchanged.
- The 31 existing conformance cases run against the default company and must pass untouched. A new case is added per rule below, each with two companies.
- Nothing in a company's books is ever written by consolidation.

## API sketch (PHP)

```php
$ledger->addCompany(['id' => 'co-a', 'name' => 'Company A', 'currency' => 'IDR']);
$a = $ledger->company('co-a');          // the same methods as today, scoped to that company
$a->addAccount([...]); $a->record([...]);

$ledger->addGroupAccount(['code' => 'G-1000', 'name' => 'Cash', 'type' => 'asset']);
$ledger->mapAccount('group', 'co-a', 'a-1010', 'G-1000');
$ledger->unmapped('group', ['co-a', 'co-b']);          // coverage

$ledger->consolidatedTrialBalance([
    'companies' => ['co-a', 'co-b'], 'scheme' => 'group', 'as_of' => '2026-01-31',
    'eliminate_intercompany' => true, 'group_currency' => 'IDR',
]);
```

Calling the old methods on `$ledger` itself keeps meaning "the default company".

## Exchange format (additive, still version 1)

*As built:* see [exchange-format.md](exchange-format.md#several-companies). `exportAll()` and `importAll()` carry the whole installation; `company($id)->export()` is one company alone. Ids stay unique across the installation, so a file that reuses an id in two companies is refused.

New optional top-level keys: `companies`, `group_accounts`, `chart_maps`, `rates`. New optional keys on accounts and entries: `company`. A file without them is a single-company file in the `default` company, as today. An older reader ignores them. Two ways to export: one company on its own (portable to any system), or the whole installation. Import matches accounts by `(company, id)` and entries by `(company, key)`.

## Sync

Cursors are per company. The origin tag still prevents echo. Intercompany links travel with both entries; a link whose other side has not arrived waits in the pending list.

## Conformance cases to write

Same account code in two companies is allowed; same key in two companies is allowed and independent; an entry cannot name an account of another company; roles are per company; year close per company; mapping type mismatch refused; unmapped coverage reported; consolidated trial balance equals the sum of company trial balances when charts map one to one; two companies with different charts map to one group account; filter by company subset; intercompany linked entries eliminate to zero; an unbalanced link is reported; currency translation with and without rates; export of one company alone re-imports into an empty ledger; the whole-installation round trip.

## Not in the first release

- Ownership percentages and non-controlling interest (full consolidation only).
- Equity-method accounting and goodwill.
- Automatic generation of intercompany mirror entries (linking is manual or by the host).
- Different fiscal calendars inside one consolidated report.

## For the accountant to decide

Which accounts count as intercompany; whether intercompany income and expense are eliminated or only balances; which translation rates apply to which accounts; the group currency; and the group chart itself. The engine measures and presents; it does not give accounting or tax advice.
