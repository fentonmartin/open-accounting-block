import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { readdir } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const php = spawnSync('php', ['-r', 'echo extension_loaded("pdo_sqlite") ? "ok" : "no";'], { encoding: 'utf8' });
const hasPhp = php.status === 0 && php.stdout === 'ok';
const skip = hasPhp ? false : 'PHP 8.1+ with pdo_sqlite is not installed';
const run = (file) => spawnSync('php', [join(ROOT, 'php', 'tests', file)], { encoding: 'utf8' });

test('php engine: unit tests pass', { skip }, () => {
  const r = run('unit.php');
  assert.equal(r.status, 0, r.stdout + r.stderr);
  assert.match(r.stdout, /0 failed/);
});

test('agent tools: the stdio program speaks the protocol and has no write path to posted entries', { skip }, () => {
  const r = run('tools.php');
  assert.equal(r.status, 0, r.stdout + r.stderr);
  assert.match(r.stdout, /0 failed/);
});

test('web app: the JSON API and the page shell answer over a real server', { skip }, () => {
  const r = run('web.php');
  assert.equal(r.status, 0, r.stdout + r.stderr);
  assert.match(r.stdout, /0 failed/);
});

test('php engine: every conformance case passes', { skip }, async () => {
  const r = run('conformance.php');
  assert.equal(r.status, 0, r.stdout + r.stderr);
  const cases = (await readdir(join(ROOT, 'spec', 'conformance', 'cases'))).filter((f) => f.endsWith('.json'));
  assert.ok(cases.length >= 20);
  assert.match(r.stdout, new RegExp(`conformance: ${cases.length} passed, 0 failed`));
});

test('conformance cases: every case file is well formed and uses known operations and codes', async () => {
  const dir = join(ROOT, 'spec', 'conformance', 'cases');
  const ops = new Set(['record', 'post_draft', 'reverse', 'amend', 'add_account', 'set_active', 'set_role', 'check_trial_balance', 'check_role', 'count_entries', 'round_trip', 'delete_account', 'change_type', 'import_chart', 'apply_pack', 'check_tax_code', 'check_account_exists', 'set_mode', 'set_automation', 'check_policy', 'record_document', 'add_company', 'add_group_account', 'map_account', 'check_unmapped', 'check_group_balances', 'check_consolidated', 'check_intercompany', 'set_rate', 'sync_document', 'delete_document', 'round_trip_all', 'import_all_doc', 'check_sale_entries', 'sync_sale', 'check_purchase_entries', 'sync_purchase', 'check_payment_entries', 'sync_payment', 'check_cash_entries', 'sync_cash', 'check_cost', 'check_fifo', 'check_batch_serial', 'check_recalculate', 'recalculate_sale', 'set_cost_method', 'check_cost_method', 'check_oversold', 'check_trace', 'cover_sale', 'trace_sale', 'tax_summary', 'tax_matches_ledger', 'check_tax_filing', 'check_profit_loss', 'check_balance_sheet', 'check_consolidated_pl', 'check_consolidated_bs', 'check_sale_profit', 'check_overview', 'close_year', 'plant', 'check_health', 'sync_asset', 'depreciate_assets', 'check_asset_entries', 'bank_link', 'bank_allow_negative', 'bank_adjust', 'bank_transfer', 'check_bank', 'repair_reclassify', 'repair_reverse', 'check_advice', 'check_nightly', 'recon_import', 'recon_auto', 'recon_match', 'recon_unmatch', 'recon_ignore', 'recon_finish', 'check_recon', 'round_trip_csv', 'check_csv_header', 'check_csv_rows', 'import_csv', 'check_text_export', 'sync_act', 'sync_run', 'check_sync', 'approval_act', 'check_approval', 'fix_header', 'fix_inventory']);
  const codes = new Set(['unbalanced', 'bad_amount', 'two_sided', 'unknown_account', 'header_account', 'inactive_account', 'has_postings', 'not_posted', 'is_reversal', 'already_reversed', 'document_entry', 'reason_required', 'key_conflict', 'key_required', 'type_mismatch', 'unknown_role', 'duplicate_account', 'unknown_entry', 'bad_date', 'bad_document', 'role_protected', 'has_children', 'bad_chart', 'bad_pack', 'unknown_kind', 'bad_mode', 'cross_company', 'unknown_company', 'duplicate_company', 'bad_company', 'map_type_mismatch', 'unknown_group_account', 'bad_group_account', 'bad_scheme', 'unmapped_balances', 'currency_mismatch', 'bad_option', 'not_draft', 'rate_missing', 'role_missing', 'bad_link', 'unknown_bank_account', 'negative_balance', 'unknown_statement', 'already_matched', 'not_matched', 'bad_match', 'statement_finished', 'open_lines', 'unknown_proposal', 'not_pending']);
  const { readFile } = await import('node:fs/promises');
  const seen = new Set();
  for (const f of (await readdir(dir)).filter((x) => x.endsWith('.json'))) {
    const c = JSON.parse(await readFile(join(dir, f), 'utf8'));
    assert.equal(c.id + '.json', f, `${f}: id matches file name`);
    assert.ok(!seen.has(c.id), `duplicate case id ${c.id}`);
    seen.add(c.id);
    assert.ok(c.title && Array.isArray(c.accounts) && Array.isArray(c.steps), `${f}: shape`);
    for (const s of c.steps) {
      assert.ok(ops.has(s.op), `${f}: unknown op ${s.op}`);
      if (s.error) assert.ok(codes.has(s.error), `${f}: unknown error code ${s.error}`);
    }
  }
});

test('host runner skeleton: the document suite passes against the engine and a wrong host is caught', { skip }, async () => {
  const r = run('host-runner.php');
  assert.equal(r.status, 0, r.stdout + r.stderr);
  assert.match(r.stdout, /host runner: (\d+) passed, 0 failed/);
  assert.ok(Number(/host runner: (\d+) passed/.exec(r.stdout)[1]) >= 40);
  const bad = spawnSync('php', [join(ROOT, 'php', 'tests', 'host-runner.php')], { encoding: 'utf8', env: { ...process.env, OAB_HOST_RUNNER_BREAK: '1' } });
  assert.equal(bad.status, 1, bad.stdout);
  assert.match(bad.stdout, /FAIL document-sync/);
  assert.match(bad.stdout, /count created: expected/);
});

test('laravel adapter: composer.json is valid, generic and points at real files', async () => {
  const { readFile, access } = await import('node:fs/promises');
  const c = JSON.parse(await readFile(join(ROOT, 'php', 'laravel', 'composer.json'), 'utf8'));
  assert.match(c.name, /^[a-z0-9-]+\/[a-z0-9-]+$/);
  assert.equal(c.license, 'MIT');
  assert.ok(c.require.php);
  for (const [ns, dir] of Object.entries(c.autoload['psr-4'])) {
    assert.ok(ns.endsWith('\\'));
    await access(join(ROOT, 'php', 'laravel', dir));
  }
  for (const p of c.extra.laravel.providers) {
    await access(join(ROOT, 'php', 'laravel', 'src', p.split('\\').pop() + '.php'));
  }
});

test('web app: every text key used by the page exists in both languages with the same keys', async () => {
  const { readFile } = await import('node:fs/promises');
  const en = JSON.parse(await readFile(join(ROOT, 'php/public/lang/en.json'), 'utf8'));
  const id = JSON.parse(await readFile(join(ROOT, 'php/public/lang/id.json'), 'utf8'));
  assert.deepEqual(Object.keys(en).sort(), Object.keys(id).sort());
  for (const k of Object.keys(en)) assert.ok(id[k] !== '' && en[k] !== '', k);
  const html = await readFile(join(ROOT, 'docs-src/app.html'), 'utf8');
  const js = await readFile(join(ROOT, 'php/public/app.js'), 'utf8');
  const used = new Set([...html.matchAll(/data-i18n="([^"]+)"/g)].map((m) => m[1]));
  for (const m of js.matchAll(/\bt\('([a-z_]+)'\)/g)) used.add(m[1]);
  for (const k of used) assert.ok(k in en, `missing text key ${k}`);
});
