#!/usr/bin/env node
// Command line for the exchange format: check a file, print a trial balance.
//   node cli/oab.mjs validate file.json
//   node cli/oab.mjs trial-balance file.json [--as-of YYYY-MM-DD]
import { readFile } from 'node:fs/promises';
import { validate } from '../src/validate.js';
import { trialBalance } from '../src/report.js';

const [, , cmd, file, ...rest] = process.argv;
const USAGE = 'usage: oab <validate|trial-balance> <file.json> [--as-of YYYY-MM-DD]';

async function load(path) {
  try {
    return JSON.parse(await readFile(path, 'utf8'));
  } catch (e) {
    console.error(`cannot read ${path}: ${e.message}`);
    process.exit(2);
  }
}

if (!cmd || !file || !['validate', 'trial-balance'].includes(cmd)) {
  console.error(USAGE);
  process.exit(2);
}

const doc = await load(file);
const result = validate(doc);

if (cmd === 'validate') {
  for (const w of result.warnings) console.log(`warning  ${w.path}: ${w.message}`);
  for (const e of result.errors) console.log(`error    ${e.path}: ${e.message}`);
  console.log(result.ok ? `ok: ${doc.accounts.length} accounts, ${doc.journals.length} journals` : `failed: ${result.errors.length} error(s)`);
  process.exit(result.ok ? 0 : 1);
}

if (!result.ok) {
  console.error('the file does not validate; run "validate" first');
  process.exit(1);
}
const i = rest.indexOf('--as-of');
const asOf = i >= 0 ? rest[i + 1] : undefined;
const tb = trialBalance(doc, asOf);
const pad = (s, n) => String(s).padStart(n);
console.log(`Trial balance${asOf ? ' as of ' + asOf : ''} (${doc.currency}, posted entries only)`);
for (const r of tb.rows) console.log(`${r.code.padEnd(8)} ${r.name.padEnd(28)} ${pad(r.debit, 14)} ${pad(r.credit, 14)}`);
console.log(`${''.padEnd(37)} ${pad(tb.debit, 14)} ${pad(tb.credit, 14)}  ${tb.balanced ? 'balanced' : 'NOT BALANCED'}`);
