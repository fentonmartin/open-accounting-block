# Conformance cases

Each file in `cases/` is one behaviour of the ledger, written so that **any implementation** can run it: this repository's PHP engine, or a host application's own ledger behind a small adapter. If two systems pass the same cases, they post the same books.

A case has:

| Key | Meaning |
|---|---|
| `id`, `title`, `why` | Name, what is checked, and the reason the rule exists |
| `accounts` | The chart to start from |
| `steps` | Operations to perform, in order |
| `expect.trial_balance` | The balance per account code after the last step, and whether it balances |

## Operations

| `op` | Does | Result keys |
|---|---|---|
| `record` | Record an entry by key. Idempotent | `result`: `created`, `unchanged` or `replaced`; or `error` |
| `post_draft` | Post a draft by id | `error` |
| `reverse` | Reverse a posted entry. `via_document: true` is the document's own correction | `save_as`, `check.reversal_date`, `error` |
| `amend` | Reverse and replace a manual entry, with a reason | `save_as`, `check.amends`, `check.reason`, `error` |
| `add_account`, `set_active`, `set_role` | Change the chart | `error` |
| `delete_account` | Delete an account nothing depends on | `error` |
| `change_type` | Change an account's type | `error` |
| `import_chart` | Import a bundled chart by name; `result` is `created` or `unchanged` for every account | |
| `apply_pack` | Apply a bundled localisation pack; `result` counts `applied`, `unchanged`, `missing` | |
| `set_mode`, `set_automation` | Choose a posting mode for a kind; switch automation on or off with an optional baseline date | `error` |
| `check_policy` | Assert `policyFor(kind, date)` is `posted`, `draft` or `skipped` | `error` |
| `record_document` | Record a document's entry with the status `policyFor` gives; `result` is `created`, `unchanged`, `replaced` or `skipped` | `status`, `save_as` |
| `add_company` | Add a company (`company_def`); any other step may carry `company` to run on that company's books, the default company when omitted | `error` |
| `add_group_account` | Add a group account (`group_def`) | `error` |
| `map_account` | Map a company account (`company`, `account`) to a group account (`group`) in a `scheme` | `error` |
| `check_unmapped` | Assert the coverage `rows` (company, code, balance) of a scheme for the `companies` | |
| `check_group_balances` | Assert group `balances` and the `unmapped` net of a scheme for the `companies` | |
| `set_rate` | Store a translation rate (`rate_def`: `from`, `to`, `kind` closing, average or historical, `date`, `rate`) | `error` |
| `tax_summary` | Run `Tax::summary` on `documents` (each: `kind` sale, sale_return, purchase or purchase_return, `status`, `date`, `total`, optional `tax`, `lines` of `price`, `quantity`, `rate`, optional `discount`), within `from` and `to`, and assert `expect`: taxable_sales, output_tax, taxable_purchases, input_tax, net_tax | `error` |
| `tax_matches_ledger` | Post each sale or sale return in `documents` through the sale adapter with the tax the summary works out, then assert the summary's output tax is `expect_output_tax` and equals the credit balance of the tax payable account | `company` |
| `check_profit_loss` | Run `Reports::profitAndLoss` (`from`, `to`) and assert `expect`: `income` and `expense` (amount per account code, natural side, only accounts that moved), `total_income`, `total_expense`, `net_profit`. Entries whose source kind is `year_close` are left out | `company`, `error` |
| `check_balance_sheet` | Run `Reports::balanceSheet` (`as_of`) and assert `expect`: `assets`, `liabilities`, `equity` (every active posting account, zero included), `current_year_profit`, totals, `balanced`. The year close is counted | `company`, `error` |
| `check_tax_filing` | Run `Tax::filing` (`from`, `to`, `formulas` of `code`, `plus`, `minus`) and assert `expect`: `codes` (amount per tax code, natural side), `untagged`, `formulas` | `company`, `error` |
| `check_sale_entries` | Run the sale adapter (`kind` `sale` or `sale_return`, `document`: date, total, tax, shipping, lines, and optionally status and cost) and assert the entries it makes: `expect` is a list of entries, each `lines` of `[role, debit, credit]`. Accounts are found by role in the company | `company`, `error` |
| `sync_sale` | Run the sale adapter on `document` (`kind` `sale` or `sale_return`, which also set the document kind `sales` or `sale_returns`) and sync the entries as document `id` at `revision`; `result` checks the counts as for `sync_document`. `document` may carry `status` and `cost` | `company`, `error` |
| `check_purchase_entries` | Run the purchase adapter (`kind` `purchase` or `purchase_return`, `document`: date, total, status) and assert the `expect` entries, each `lines` of `[role, debit, credit]` | `company`, `error` |
| `sync_purchase` | Run the purchase adapter and sync the entries as document `id` at `revision` (document kind `purchases` or `purchase_returns`); `result` checks counts as for `sync_document` | `company`, `error` |
| `check_payment_entries` | Run the payment adapter (`kind` `sale`, `purchase`, `sale_return` or `purchase_return`, `document`: date and either amount and account, or parts) and assert the `expect` entries, each `lines` of `[account id, debit, credit]` | `company`, `error` |
| `sync_payment` | Run the payment adapter and sync the entry as document `id` at `revision`; the document kind comes from the payment kind (`payments`, `purchase_payments`, `sale_return_payments`, `purchase_return_payments`); `result` checks counts as for `sync_document` | `company`, `error` |
| `check_cash_entries` | Run the cash adapter (`kind` `expense`, `deposit`, `opening`, `float` or `transfer`, `document`) and assert the `expect` entries, each `lines` of `[account id, debit, credit]` | `company`, `error` |
| `bank_link` | Link a bank account to a ledger account (`bank`: `id`, `account`, optional `name`, `parent`) | `company`, `error` |
| `bank_allow_negative` | Switch the negative-balance setting (`allow`) | `company` |
| `bank_adjust` | Set the balance of bank account `bank` to `balance` on `date` with a `reason`; optional `options` (`counter`, `post`); `want` checks `before`, `after`, `delta`, `posted` | `company`, `error` |
| `bank_transfer` | Transfer between two linked accounts (`transfer`: `id`, `from`, `to`, `amount`, `date`, optional `difference`) | `company`, `error` |
| `check_bank` | Assert `balances` (bank id to balance), `history` (adjustments, compared on the keys given) and `virtual` flags | `company` |
| `recon_import` | Store a statement (`statement`: `id`, `bank`, `period_start`, `period_end`, `opening`, `closing`, `lines`), or a CSV one (`statement_id`, `bank`, `csv`, optional `name`) | `company`, `error` |
| `recon_auto` | Auto-match statement `statement_id` (optional `options.window`); optional `matched` count to assert | `company`, `error` |
| `recon_match` | Match `line` of `statement_id` to the entry with key `entry` | `company`, `error` |
| `recon_unmatch` | Free `line` of `statement_id` | `company`, `error` |
| `recon_ignore` | Ignore `line` of `statement_id` | `company`, `error` |
| `recon_finish` | Finish `statement_id` | `company`, `error` |
| `check_recon` | Assert parts of the report in `expect`: `status`, `counts`, `difference`, `matched_total`, `ignored_total`, `outstanding` (entry keys), `matches` (line number to entry key) | `company` |
| `round_trip_csv` | Export the company as three CSV files, import them into an empty ledger, and assert the same entries, trial balance and CSV text, and that a second import changes nothing. |
| `check_csv_header` | `files`: the expected header row of `accounts`, `entries` and `lines`. |
| `check_csv_rows` | `counts`: the expected number of data rows of `accounts`, `entries` and `lines`. |
| `import_csv` | Import `files` (`accounts`, `entries`, `lines` as CSV text). `result` asserts every account and entry outcome. Errors: `bad_document`. |
| `approval_act` | One step of the approval queue (`Approvals`): `action` is `propose` (`key`, `entry`, `at`, `hours`), `approve` (`id`, `by`, `at`, `post`), `reject`, `execute` or `expire` (`at`); `id` may be `$var`, `save_as` keeps the proposal id; `expect` compares fields of the returned proposal (`status`, `replayed`, `id`, `error`, `expired`) | `company`, `error` |
| `check_approval` | Read a proposal: `expect` fields (`status`, `decided_by`, `post`, `note`, `entry`), `preview_has` (texts the server-made preview must contain), `entry_status` (status of the entry it made, null before it ran), `count` (number of proposals per status) | `company` |
| `sync_act` | Act on one side of a two-ledger case: `side` (`a` default, `b`), optional `add_company`, `account`, `entry`, `company`. |
| `sync_run` | Pull changes `from` one side `to` the other (or apply a literal `batch`) and assert `result` (entry key to outcome), `accounts_result`, `reported` (count), `pending`, `resolved`, `stopped`. Options: `since`/`save_cursor` (variable names), `limit`, `dry_run`, `only`, `reverse_order`, `sender_is_host`, `company`. |
| `check_sync` | Assert `counts` and `pending` per side, `same_entries` (same keys and trial balance), and `origin` (side, then key, to origin). |
| `check_text_export` | Export the plain-text ledger in `currency` and assert every string in `contains` is a whole line of it. |
| `sync_cash` | Run the cash adapter and sync the entry as document `id` at `revision`; kinds `expenses`, `deposits`, `openings` (the id is always the account, so it posts once) and `transfers` (float and transfer); `result` as for `sync_document` | `company`, `error` |
| `check_cost` | Run the moving average cost arithmetic (`fn` `receive`: `on_hand`, `cost`, `quantity`, `price`, optional `service`; `revise`: `on_hand`, `cost`, `remove` and `add` lists of `{quantity, price, service?}`; `landed`: `unit_cost`, `line_total`, `quantity`, `grand_total`, `line_totals`) and assert the new cost as `expect`, a string with four decimals. Pure arithmetic: no company, no entries | `error` |
| `set_cost_method` | Choose the cost method (`method`: off, manual, average, fifo) of the bound company | `error` |
| `check_cost_method` | Assert the company's cost method as `expect` (average when none was chosen) | |
| `check_fifo` | Run a list of `steps` on one in-memory FIFO book. Each step has `act`: `receive` (`layer`, `quantity`, `cost`, optional `date`), `remove` (`layer`), `take` (`document`, `line`, `quantity`, `fallback`, `expect` `{cost, covered, short}`), `release`, `restore` (`document`, `line`, `quantity`, `expect` `{cost, restored}`), `left` (`layer`, `expect`). Pure arithmetic | `error` |
| `check_batch_serial` | Price one line from its batches and serials: `quantity`, `product_cost`, `batches` (`qty`, `cost` or null), `serials` (`id`, `cost` or null), optional `own_unit` (default true) and `is_return` (default false); `expect` `{cost, covered, rest}`. Pure arithmetic | `error` |
| `check_recalculate` | `PostedCost::recalculate` on `posted` and `today` (line id to cost); `expect` is the whole result `{lines, total, filled, unknown, changed}`. Pure arithmetic | `error` |
| `recalculate_sale` | `Sale::recalculate` on the bound company: `kind`, `id`, `revision`, `document` (no cost), `posted`, `today`; `expect` is checked against the cost result, `result` against the sync counts | `error` |
| `check_oversold` | `Oversold` on a fresh FIFO book: `steps` of `receive`, `take`, `status` (`document`, `line`) and `cover` (`document`, `lines` of quantity and fallback); `expect` on a step is the whole result | `error` |
| `check_trace` | `Trace::sale` on a FIFO book built from `fifo` steps, with `document`, `lines`, `expenses`, `entries`; `expect` is the whole result. Pure | `error` |
| `cover_sale` | `Sale::cover` on the bound company: `fifo` steps, `id`, `revision`, `document` (no cost), `lines`; `expect` is checked against the cover result, `result` against the sync counts | `error` |
| `trace_sale` | `Sale::trace` on the bound company with a FIFO book from `fifo`; `expect` is `{flags, cost, sources, entries}` where each entry is `[state, ["code:debit/credit", ...]]` | `error` |
| `close_year` | `YearClose::close` on the bound company for `year`; `expect` compares `status` (`closed`, `already_closed`, `nothing`) and `net_profit` | `company`, `error` |
| `check_asset_entries` | Run `Assets::entries` for `step` (`acquire`, `cost`, `in_service`, `payment`, `opening`, `dispose`) on `document` and assert `expect`, a list of entries each a list of `[account id, debit, credit]` | `company`, `error` |
| `sync_asset` | Run `Assets::entries` and sync the result as document `id` (kind from the step: `assets`, `asset_costs`, `asset_in_service`, `asset_payments`, `asset_openings`, `asset_disposals`); `result` checks counts as for `sync_document` | `company`, `error` |
| `depreciate_assets` | `Assets::depreciate` on the bound company for `assets` and `month` (YYYY-MM); `expect` compares `charged`, `total`, `skipped` | `company`, `error` |
| `plant` | Test helper, not a ledger operation: write straight into storage, past every rule, to build a damaged ledger. `journal` (`id`, `date`, optional `status`, `source_kind`, `source_id`, `lines` of `account`, `debit`, `credit`), `set_parent` (`account`, `parent`), `set_type` (`account`, `type`); `company` names the company of the journal | |
| `check_health` | `Ledger::health` on the bound company, with optional `documents` (kind to the ids that still exist), `inventory` (true), `stock_value`, `sale_costs` and `should_have` (see `Health`), and an optional `detail` (subject to fields that must match in the finding); `expect` is the whole list of findings as `[check, subject, fix]`, in the order the checks run | `company` |
| `check_advice` | `Ledger::advice` on the bound company with `lang` (`en`, default, or `id`) and the same options as `check_health`; `light` is the light of the whole run, `expect` the checks as `[check, light]` in order, `detail` fields of a check that must match, `says` text that a part (`what`, `why`, `impact`, `how`) must contain | `company` |
| `check_nightly` | `Ledger::healthNightly` at time `at` with the same options as `check_health`; `expect` is the stored summary (`checked_at`, `ok`, `problems`, `checks`), which `Ledger::lastHealth` must return too | `company` |
| `repair_reclassify` | `Repair::reclassify`: `lines` (list of `{entry, line}`), `to`, optional `date`, `reason`. With `preview: true` it runs inside `Ledger::preview` and `changes` (account code to net, debit minus credit) must match exactly; `result` compares `moved`, `skipped`, `entries` (a count) | `company` |
| `repair_reverse` | `Repair::reverse` on the source `kind` and `id`; same `preview`, `changes`, `result` (`reversed`, `discarded`) | `company` |
| `fix_header` | `HealthFix::fixHeader` on `account`; same `preview`, `changes`, `result` (`entries`, `moved`, `skipped`, `created`) and `error` | `company`, `date`, `reason` |
| `fix_inventory` | `HealthFix::fixInventory`; same `preview`, `changes`, `result` (`entries`, `moved`, `skipped`, `unresolved` as a list) | `company`, `date`, `reason` |
| `check_sale_profit` | `SaleProfit::figures` on the bound company for each of `sales` (`id`, optional `returns`, `expenses`, `commission`); `expect` is compared per figure (`sales`, `cost_of_goods`, `other_sale_costs`, `gross_profit`, `linked_costs`, `commission`, `net_profit`, `in_books`, `margin`); `equals_profit_loss` (`from`, `to`) checks that the net profit of all listed sales plus their commissions equals the profit and loss of the books | `company`, `error` |
| `check_overview` | `BusinessOverview::overview` on the bound company with `from`, `to`, `compare`, `cash`; `want` lists parts of the result, and for an object only the named keys are compared | `company`, `error` |
| `check_intercompany` | Assert the unmatched intercompany links (`rows` of `link`, `status` one_sided or mismatch, `difference`) of the `companies`; a matched link is not listed. Entries are linked with `link` inside a `record` entry | |
| `check_consolidated` | Assert the consolidated trial balance of the `companies` (options `scheme`, `as_of`, `unmapped`, `types`, `branch`, `drill`, `eliminate_intercompany`, `group_currency`): `rows` per group code with a column per company and a `total`; `unmapped_line` when the flagged line is shown; with `drill` the rows must add back to the total and `drill_entries` counts the entries; `equals_company_sum` checks the total against the company trial balances; `sums_to_zero` checks that all rows, including the translation difference row, add to zero | `error` |
| `check_consolidated_pl`, `check_consolidated_bs` | Assert the consolidated profit and loss (`from`, `to`) or balance sheet (`as_of`) of the `companies` (options `scheme`, `unmapped`, `branch`, `drill`, `eliminate_intercompany`, `group_currency`). `want` lists the parts to compare: rows per group code with a column per company and a `total`, natural-sided; totals; `balanced` for the balance sheet; `equals_company_sum` checks the combined net profit against the company reports | `error` |
| `sync_document` | Make the entries of one document (`kind`, `id`, `revision`, `entries`) exactly the given set; `result` checks any of the counts `created`, `unchanged`, `replaced`, `reposted`, `reversed`, `discarded`, `skipped` | `company`, `error` |
| `delete_document` | Reverse everything a document produced and discard its drafts; same `result` counts | `company` |
| `check_trial_balance`, `check_role`, `count_entries`, `check_tax_code`, `check_account_exists` | Assert, mid-case | |
| `round_trip_all` | Export the whole installation, dry-run and import it into an empty ledger, compare every company's trial balance, the intercompany check, the group balances and the second export, import again (all `unchanged`). The case may name `company` on `round_trip` to export one company alone | |
| `import_all_doc` | Import a whole-installation `doc` into an empty ledger | `error` |
| `round_trip` | Export, import into an empty ledger, compare, import again (must be all `unchanged`) | |

`$name` in an `id` refers to an entry saved earlier with `save_as`.

## Error codes

A refusal is reported with a stable code, the same in every implementation:
`unbalanced`, `bad_amount`, `two_sided`, `unknown_account`, `header_account`, `inactive_account`, `has_postings`, `not_posted`, `is_reversal`, `already_reversed`, `document_entry`, `reason_required`, `key_conflict`, `key_required`, `type_mismatch`, `unknown_role`, `duplicate_account`, `unknown_entry`, `bad_date`, `bad_document`, `role_protected`, `has_children`, `bad_chart`, `bad_pack`, `unknown_kind`, `bad_mode`, `cross_company`, `unknown_company`, `duplicate_company`, `bad_company`, `map_type_mismatch`, `unknown_group_account`, `bad_group_account`, `bad_scheme`, `unmapped_balances`, `currency_mismatch`, `bad_option`, `rate_missing`, `role_missing`, `bad_link`, `unknown_bank_account`, `negative_balance`, `unknown_statement`, `already_matched`, `not_matched`, `bad_match`, `statement_finished`, `open_lines`, `unknown_proposal`, `not_pending`.

## Running

```
php php/tests/conformance.php
```

## Adding a case

A change to a posting rule starts here. Write the case, watch it fail, change the engine, watch it pass. A host application that mirrors the rule must pass the same case before the change is released.
