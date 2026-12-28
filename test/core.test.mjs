import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import { parse, format, isDecimal } from '../src/decimal.js';
import { validate } from '../src/validate.js';
import { trialBalance } from '../src/report.js';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const fixture = async () => JSON.parse(await readFile(join(ROOT, 'spec', 'fixtures', 'minimal-shop.json'), 'utf8'));
const msgs = (r) => r.errors.map((e) => `${e.path}: ${e.message}`).join('\n');

test('decimal: exact parsing and formatting, no floats', () => {
  assert.equal(parse('1250.50'), 1250500000n);
  assert.equal(parse('-0.000001'), -1n);
  assert.equal(format(parse('0.1') + parse('0.2')), '0.30');
  assert.equal(format(parse('1250.5'), 2), '1250.50');
  assert.equal(format(parse('1.123456'), 2), '1.123456');
  assert.equal(isDecimal('1,250.50'), false);
  assert.equal(isDecimal('1e3'), false);
  assert.equal(isDecimal(12.5), false);
  assert.equal(isDecimal('1.1234567'), false);
  assert.throws(() => parse('abc'), TypeError);
});

test('fixture: the worked example is a valid exchange file', async () => {
  const r = validate(await fixture());
  assert.equal(r.ok, true, msgs(r));
  assert.deepEqual(r.warnings, []);
});

test('trial balance: counts posted entries only, and balances', async () => {
  const tb = trialBalance(await fixture());
  assert.equal(tb.balanced, true);
  assert.equal(tb.debit, tb.credit);
  const cash = tb.rows.find((r) => r.code === '1010');
  assert.equal(cash.balance, '6220000.00', 'cash: 10,000,000 + 2,220,000 - 6,000,000 - 1,500,000 + 1,500,000');
  const rent = tb.rows.find((r) => r.code === '5200');
  assert.equal(rent.balance, '0.00', 'the posted rent was reversed; the draft rent does not count');
  const tax = tb.rows.find((r) => r.code === '2200');
  assert.equal(tax.balance, '-200000.00');
});

test('trial balance: as-of date leaves later entries out', async () => {
  const tb = trialBalance(await fixture(), '2026-01-05');
  assert.deepEqual(tb.rows.map((r) => r.code), ['1010', '1200', '2100', '3100']);
  assert.equal(tb.balanced, true);
});

const mutations = {
  'an entry that does not balance': (d) => { d.journals[0].lines[0].debit = '9999999.99'; },
  'a posted line on a header account': (d) => { d.journals[0].lines[0].account = 'a-1000'; },
  'a duplicate idempotency key': (d) => { d.journals[1].key = d.journals[0].key; },
  'an amount as a float': (d) => { d.journals[0].lines[0].debit = 100.5; },
  'an amount with a thousands separator': (d) => { d.journals[0].lines[0].debit = '10,000,000.00'; },
  'a negative amount': (d) => { d.journals[0].lines[0].debit = '-5'; d.journals[0].lines[1].credit = '-5'; },
  'a line with both sides non-zero': (d) => { d.journals[0].lines[0].credit = '1'; },
  'an unknown account': (d) => { d.journals[0].lines[1].account = 'nope'; },
  'a role carried by two accounts': (d) => { d.accounts.find((a) => a.id === 'a-1100').role = 'cash'; },
  'a child of another type than its parent': (d) => { d.accounts.find((a) => a.id === 'a-1010').type = 'expense'; },
  'an impossible date': (d) => { d.journals[0].date = '2026-02-30'; },
  'a reversal that does not mirror': (d) => { const j = d.journals.find((x) => x.reverses); j.lines[0].debit = '1'; j.lines[1].credit = '1'; },
  'a reversal of a draft': (d) => { d.journals.find((x) => x.id === 'j-008').status = 'draft'; },
  'a wrong version': (d) => { d.version = 2; },
  'a one-line entry': (d) => { d.journals[0].lines.pop(); },
  'a duplicate account code': (d) => { d.accounts[2].code = d.accounts[1].code; },
};
for (const [name, mutate] of Object.entries(mutations)) {
  test(`checker rejects ${name}`, async () => {
    const d = await fixture();
    mutate(d);
    const r = validate(d);
    assert.equal(r.ok, false, `expected an error for ${name}`);
  });
}

test('checker: a draft on a header account is allowed to exist, a posted one is not', async () => {
  const d = await fixture();
  d.journals.find((j) => j.status === 'draft').lines[0].account = 'a-5000';
  assert.equal(validate(d).ok, true);
});

test('checker: not an object, wrong types', () => {
  assert.equal(validate(null).ok, false);
  assert.equal(validate([]).ok, false);
  assert.equal(validate({ format: 'open-accounting-block', version: 1, currency: 'idr', accounts: [], journals: [] }).ok, false);
});

test('cli: validate exits 0 on the fixture and 1 on a broken file; trial-balance prints', async () => {
  const cli = join(ROOT, 'cli', 'oab.mjs');
  const good = spawnSync(process.execPath, [cli, 'validate', join(ROOT, 'spec', 'fixtures', 'minimal-shop.json')], { encoding: 'utf8' });
  assert.equal(good.status, 0, good.stdout + good.stderr);
  assert.match(good.stdout, /ok: 15 accounts, 10 journals/);
  const tb = spawnSync(process.execPath, [cli, 'trial-balance', join(ROOT, 'spec', 'fixtures', 'minimal-shop.json')], { encoding: 'utf8' });
  assert.equal(tb.status, 0);
  assert.match(tb.stdout, /balanced/);
  const usage = spawnSync(process.execPath, [cli], { encoding: 'utf8' });
  assert.equal(usage.status, 2);
  const missing = spawnSync(process.execPath, [cli, 'validate', join(ROOT, 'nope.json')], { encoding: 'utf8' });
  assert.equal(missing.status, 2);
});

const multi = async () => JSON.parse(await readFile(join(ROOT, 'spec', 'fixtures', 'multi-company.json'), 'utf8'));

test('multi-company: the worked example validates, with the same account code in two companies', async () => {
  const doc = await multi();
  const r = validate(doc);
  assert.equal(r.ok, true, msgs(r));
  assert.equal(doc.accounts.filter((a) => a.code === '1010').length, 2);
  assert.equal(doc.journals.filter((j) => j.key === 'loan:1:1').length, 2);
});

test('multi-company: a single-company file still validates unchanged, and an old reader ignores the new keys', async () => {
  const one = await fixture();
  assert.equal(validate(one).ok, true);
  const doc = await multi();
  const stripped = { ...doc, companies: undefined, group_accounts: undefined, chart_maps: undefined, rates: undefined };
  // an old reader sees one company: it ignores the unknown keys but does not know the company key either
  const oldView = { format: doc.format, version: doc.version, currency: doc.currency, accounts: doc.accounts.filter((a) => a.company === 'co-a').map(({ company, ...a }) => a), journals: doc.journals.filter((j) => j.company === 'co-a').map(({ company, ...j }) => j) };
  const r = validate(oldView);
  assert.equal(r.ok, true, msgs(r));
  assert.equal(stripped.accounts.length, 8);
});

test('multi-company: an entry cannot use an account of another company', async () => {
  const doc = await multi();
  doc.journals.find((j) => j.id === 'jb-2').lines[0].account = 'a-1010';
  const r = validate(doc);
  assert.equal(r.ok, false);
  assert.match(msgs(r), /belongs to company "co-a"/);
});

test('multi-company: each company must balance and keys are unique per company only', async () => {
  const doc = await multi();
  doc.journals.find((j) => j.id === 'jb-1').lines[0].debit = '99999';
  assert.match(msgs(validate(doc)), /does not balance/);
  const dup = await multi();
  dup.journals.find((j) => j.id === 'jb-2').key = 'sale:1:1';
  assert.equal(validate(dup).ok, true);
  dup.journals.find((j) => j.id === 'jb-2').key = 'loan:1:1';
  assert.match(msgs(validate(dup)), /duplicate idempotency key/);
});

test('multi-company: mapping type rule, unknown company, unknown group account and rates', async () => {
  let doc = await multi();
  doc.chart_maps[0].group = 'G-2500';
  assert.match(msgs(validate(doc)), /cannot map/);
  doc = await multi();
  doc.accounts[0].company = 'nope';
  assert.match(msgs(validate(doc)), /not declared/);
  doc = await multi();
  doc.chart_maps[0].group = 'G-9999';
  assert.match(msgs(validate(doc)), /unknown group account/);
  doc = await multi();
  doc.rates = [{ from: 'USD', to: 'IDR', kind: 'closing', date: '2026-01-31', rate: '15000.5' }, { from: 'USD', to: 'IDR', kind: 'weekly', date: '2026-01-31', rate: '0' }];
  const r = validate(doc);
  assert.match(msgs(r), /rates\[1\]\.kind/);
  assert.match(msgs(r), /rates\[1\]\.rate/);
  assert.doesNotMatch(msgs(r), /rates\[0\]/);
});

test('multi-company: an account id used by two companies is an error', async () => {
  const doc = await multi();
  doc.accounts.find((a) => a.company === 'co-b' && a.code === '1010').id = 'a-1010';
  assert.match(msgs(validate(doc)), /used by two companies/);
});
