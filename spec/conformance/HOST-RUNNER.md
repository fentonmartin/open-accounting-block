# Writing a host runner

A host application keeps its own ledger. This guide shows how to prove that ledger posts the same books as the reference engine, using the document-level conformance suite.

The idea: the case files are data. A *runner* reads them, feeds every step to your ledger, and compares your answer with the case. You write the small adapter. The runner never decides a rule.

## The document suite

A case is in the **document suite** when every step uses only these operations:

`add_account`, `add_company`, `count_entries`, `check_trial_balance`, `check_sale_entries`, `sync_sale`, `check_purchase_entries`, `sync_purchase`, `check_payment_entries`, `sync_payment`, `check_cash_entries`, `sync_cash`, `sync_document`, `delete_document`.

These cover what a host does every day: turn a sale, purchase, payment or cash movement into entries, and keep the entries of one document in step when the document is edited or deleted. Other cases (reports, costing, health, reconciliation, sync) are outside the suite and the runner lists them as skipped. A case with a final `expect.trial_balance` is checked at the end.

## The runner skeleton

`spec/conformance/host-runner/HostRunner.php` is a reference runner in PHP 8.1. It takes one callable per operation, plus `start`:

```php
require 'HostRunner.php';
$runner = new HostRunner([
    'start' => function (array $accounts, array $case) { /* empty books, add these accounts */ },
    'check_sale_entries' => function (array $step) { /* return the entries */ },
    // ... one callable for every operation in the list above
]);
$report = $runner->runFolder('spec/conformance/cases');
```

`$report` has `passed` (case ids), `failed` (case id to a list of differences) and `skipped`. The constructor refuses a missing callable, so a gap cannot pass silently. A worked example wired to this repository's engine is `php/tests/host-runner.php` (`php php/tests/host-runner.php`).

A runner in another language needs the same few lines: read each file, loop over `steps`, call your adapter, compare.

## What each callable gets and returns

Every callable gets the **step**, exactly as written in the case file. If the step has `company`, use that company's books; otherwise the default company.

**start** `(accounts, case)`: create empty books and add `accounts`. An account is `id`, `code`, `name`, `type`, optional `parent`, `posting`, `role`, `active`.

**add_account** `(step)`: add `step.account`. **add_company**: add `step.company_def`.

**count_entries**: return the number of entries (posted and draft) in the books, as an integer.

**check_trial_balance**: return `['balances' => [code => balance], 'balanced' => bool]`. Balances are decimal strings, debit positive and credit negative; accounts at zero are left out unless `step.include_zero`. Honour `step.as_of`.

**check_sale_entries** (`kind` `sale` or `sale_return`) and **check_purchase_entries** (`kind` `purchase` or `purchase_return`): build the entries from `step.document`, write nothing, and return a list:

```json
[ {"lines": [["receivable", "2220000.00", "0"], ["revenue", "0", "2220000.00"]]},
  {"lines": [["revenue", "220000.00", "0"], ["tax_payable", "0", "200000.00"]]} ]
```

Each line is `[role, debit, credit]`. The role is the role of the account your ledger chose (the case's chart sets the roles). Order of entries and lines matters.

Input `document` for a sale: `date`, `total`, optional `tax`, `shipping`, `status`, `cost`. For a purchase: `date`, `total`, `status`.

**check_payment_entries** (`kind` `sale`, `purchase`, `sale_return`, `purchase_return`) and **check_cash_entries** (`kind` `expense`, `deposit`, `opening`, `float`, `transfer`): the same list, but each line is `[account id, debit, credit]`. Payment input is `date` and either `amount` and `account`, or `parts` (a list of `account` and `amount`). Cash input is `date`, `amount`, and the accounts the kind needs (`account`, `from`, `to`, `category`).

**sync_sale, sync_purchase, sync_payment, sync_cash**: build the entries as above, then make them the entries of document `step.id` at `step.revision`, of the document kind your ledger uses (`sales`, `sale_returns`, `purchases`, `purchase_returns`, `payments`, and so on). **sync_document** does the same with the literal `step.entries`. **delete_document** reverses what document `step.kind`/`step.id` produced and discards its drafts. All return counts:

```json
{"created": 1, "unchanged": 0, "replaced": 0, "reversed": 0, "reposted": 0}
```

The case's `result` names the counts that must match; the others are not compared.

## Refusals

When the step has an `error`, your ledger must refuse with that code (the list is in `README.md` of this folder). Throw `HostRefusal($code)`. A step that should be refused and is not, or is refused with another code, is a difference. A step with no `error` that is refused is a difference too.

## Reporting differences

Report per case, one sentence per difference, with the step number and what each side said, for example `step 3 (sync_sale): count replaced: expected 1, got 0`. The runner does this for you. Then decide, for every difference, who is right:

- the case is a documented rule: fix the host, or
- the host rule is deliberate and the case should change: change the case **first** in this repository, with a reason in `why`, and every implementation follows.

Never edit a case to make one host pass.

## Checking your runner

Run it against a ledger you know is wrong (for example, return no counts from `sync_document`). It must fail. `php/tests/host-runner.php` does this with `OAB_HOST_RUNNER_BREAK=1`, and `npm test` asserts both runs.
