// Reference checker for the exchange format (spec/exchange-format.md). Pure: takes a parsed object, returns findings.
import { isDecimal, parse, ZERO } from './decimal.js';

export const FORMAT = 'open-accounting-block';
export const FORMAT_VERSION = 1;
export const ACCOUNT_TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];
export const STATUSES = ['draft', 'posted'];
const DATE = /^\d{4}-\d{2}-\d{2}$/;
const CODE = /^[A-Z]{3}$/;

function validDate(s) {
  if (typeof s !== 'string' || !DATE.test(s)) return false;
  const d = new Date(s + 'T00:00:00Z');
  return !Number.isNaN(d.getTime()) && d.toISOString().slice(0, 10) === s;
}

/**
 * Check one single-company document. Returns { ok, errors, warnings }. Every finding is { path, message }.
 * Errors make a file unsafe to import; warnings are worth a look but do not block.
 */
function validateOne(doc) {
  const errors = [];
  const warnings = [];
  const err = (path, message) => errors.push({ path, message });
  const warn = (path, message) => warnings.push({ path, message });

  if (!doc || typeof doc !== 'object' || Array.isArray(doc)) {
    err('$', 'document must be a JSON object');
    return { ok: false, errors, warnings };
  }
  if (doc.format !== FORMAT) err('format', `must be "${FORMAT}"`);
  if (doc.version !== FORMAT_VERSION) err('version', `must be ${FORMAT_VERSION}`);
  if (typeof doc.currency !== 'string' || !CODE.test(doc.currency)) err('currency', 'must be a three-letter upper-case code, for example "IDR"');
  if (!Array.isArray(doc.accounts)) err('accounts', 'must be an array');
  if (!Array.isArray(doc.journals)) err('journals', 'must be an array');
  if (errors.length) return { ok: false, errors, warnings };

  // ---- accounts ----
  const byId = new Map();
  const codes = new Set();
  const roles = new Map();
  doc.accounts.forEach((a, i) => {
    const p = `accounts[${i}]`;
    if (!a || typeof a !== 'object') return err(p, 'must be an object');
    if (typeof a.id !== 'string' || !a.id) return err(`${p}.id`, 'required string');
    if (byId.has(a.id)) err(`${p}.id`, `duplicate account id "${a.id}"`);
    if (typeof a.code !== 'string' || !a.code) err(`${p}.code`, 'required string');
    else if (codes.has(a.code)) err(`${p}.code`, `duplicate account code "${a.code}"`);
    else codes.add(a.code);
    if (typeof a.name !== 'string' || !a.name) err(`${p}.name`, 'required string');
    if (!ACCOUNT_TYPES.includes(a.type)) err(`${p}.type`, `must be one of ${ACCOUNT_TYPES.join(', ')}`);
    if (typeof a.posting !== 'boolean') err(`${p}.posting`, 'required boolean (false marks a header account)');
    if (a.role != null) {
      if (typeof a.role !== 'string') err(`${p}.role`, 'must be a string');
      else if (roles.has(a.role)) err(`${p}.role`, `role "${a.role}" is carried by two accounts`);
      else roles.set(a.role, a.id);
    }
    byId.set(a.id, a);
  });
  doc.accounts.forEach((a, i) => {
    if (a && a.parent != null) {
      const p = `accounts[${i}].parent`;
      const parent = byId.get(a.parent);
      if (!parent) return err(p, `unknown parent "${a.parent}"`);
      if (parent.type !== a.type) err(p, `account type "${a.type}" differs from its parent's "${parent.type}"`);
      // cycle check
      const seen = new Set([a.id]);
      for (let cur = parent; cur; cur = byId.get(cur.parent)) {
        if (seen.has(cur.id)) { err(p, 'parent chain loops'); break; }
        seen.add(cur.id);
      }
    }
  });
  const hasChild = new Set(doc.accounts.filter((a) => a && a.parent).map((a) => a.parent));

  // ---- journals ----
  const journals = new Map();
  const keys = new Set();
  doc.journals.forEach((j, i) => {
    const p = `journals[${i}]`;
    if (!j || typeof j !== 'object') return err(p, 'must be an object');
    if (typeof j.id !== 'string' || !j.id) return err(`${p}.id`, 'required string');
    if (journals.has(j.id)) err(`${p}.id`, `duplicate journal id "${j.id}"`);
    journals.set(j.id, j);
    if (typeof j.key !== 'string' || !j.key) err(`${p}.key`, 'required idempotency key');
    else if (keys.has(j.key)) err(`${p}.key`, `duplicate idempotency key "${j.key}"`);
    else keys.add(j.key);
    if (!validDate(j.date)) err(`${p}.date`, 'must be a real date, YYYY-MM-DD');
    if (!STATUSES.includes(j.status)) err(`${p}.status`, `must be one of ${STATUSES.join(', ')}`);
    if (!Array.isArray(j.lines) || j.lines.length < 2) { err(`${p}.lines`, 'needs at least two lines'); return; }

    let debit = ZERO;
    let credit = ZERO;
    j.lines.forEach((l, k) => {
      const lp = `${p}.lines[${k}]`;
      if (!l || typeof l !== 'object') return err(lp, 'must be an object');
      const acc = byId.get(l.account);
      if (!acc) err(`${lp}.account`, `unknown account "${l.account}"`);
      const dOk = isDecimal(l.debit);
      const cOk = isDecimal(l.credit);
      if (!dOk) err(`${lp}.debit`, 'must be a decimal string such as "0" or "1250.50"');
      if (!cOk) err(`${lp}.credit`, 'must be a decimal string such as "0" or "1250.50"');
      if (!dOk || !cOk) return;
      const d = parse(l.debit);
      const c = parse(l.credit);
      if (d < 0n || c < 0n) err(lp, 'amounts cannot be negative; use the other side instead');
      if ((d === 0n) === (c === 0n)) err(lp, 'exactly one of debit and credit must be non-zero');
      debit += d;
      credit += c;
      if (acc && j.status === 'posted') {
        if (!acc.posting || hasChild.has(acc.id)) err(`${lp}.account`, `"${acc.code}" is a header account and cannot be posted to`);
        if (acc.active === false) warn(`${lp}.account`, `"${acc.code}" is inactive`);
      }
    });
    if (debit !== credit) err(`${p}.lines`, `entry does not balance: debit ${debit} and credit ${credit} (millionths)`);
  });

  // reversals must mirror what they reverse
  doc.journals.forEach((j, i) => {
    if (!j || j.reverses == null) return;
    const p = `journals[${i}].reverses`;
    const target = journals.get(j.reverses);
    if (!target) return err(p, `unknown journal "${j.reverses}"`);
    if (target.status !== 'posted' || j.status !== 'posted') err(p, 'a reversal and the entry it reverses must both be posted');
    if (target.reverses != null) err(p, 'cannot reverse a reversal; post a new entry instead');
    const sum = (entry, swap) => {
      const m = new Map();
      for (const l of entry.lines || []) {
        if (!isDecimal(l.debit) || !isDecimal(l.credit)) continue;
        const net = swap ? parse(l.credit) - parse(l.debit) : parse(l.debit) - parse(l.credit);
        m.set(l.account, (m.get(l.account) || ZERO) + net);
      }
      return m;
    };
    const a = sum(target, true);
    const b = sum(j, false);
    const accounts = new Set([...a.keys(), ...b.keys()]);
    for (const k of accounts) if ((a.get(k) || ZERO) !== (b.get(k) || ZERO)) { err(p, `does not mirror "${target.id}" on account "${k}"`); break; }
    const dup = doc.journals.filter((x) => x && x.reverses === j.reverses && x.status === 'posted');
    if (dup.length > 1) warn(p, `"${j.reverses}" is reversed more than once`);
  });

  return { ok: errors.length === 0, errors, warnings };
}

const RATE_KINDS = ['closing', 'average', 'historical'];
const DEFAULT_COMPANY = 'default';

function isMultiCompany(doc) {
  if (!doc || typeof doc !== 'object' || Array.isArray(doc)) return false;
  if (Array.isArray(doc.companies)) return true;
  const has = (list) => Array.isArray(list) && list.some((x) => x && typeof x === 'object' && x.company != null);
  return has(doc.accounts) || has(doc.journals);
}

/**
 * Check an exchange document. A document without the multi-company keys is checked as one company, exactly as
 * before. With `companies` (or a `company` key on a row) every company is checked on its own: balance, codes, roles
 * and keys unique per company, an entry using only its own company's accounts; then the group chart, the mappings
 * and the rates. Returns { ok, errors, warnings }; every finding is { path, message }.
 */
export function validate(doc) {
  if (!isMultiCompany(doc)) return validateOne(doc);
  const errors = [];
  const warnings = [];
  const err = (path, message) => errors.push({ path, message });
  if (doc.format !== FORMAT) err('format', `must be "${FORMAT}"`);
  if (doc.version !== FORMAT_VERSION) err('version', `must be ${FORMAT_VERSION}`);
  if (typeof doc.currency !== 'string' || !CODE.test(doc.currency)) err('currency', 'must be a three-letter upper-case code, for example "IDR"');
  if (!Array.isArray(doc.accounts)) err('accounts', 'must be an array');
  if (!Array.isArray(doc.journals)) err('journals', 'must be an array');
  if (errors.length) return { ok: false, errors, warnings };

  // ---- companies ----
  const companies = new Map([[DEFAULT_COMPANY, { id: DEFAULT_COMPANY }]]);
  if (doc.companies !== undefined && !Array.isArray(doc.companies)) err('companies', 'must be an array');
  (Array.isArray(doc.companies) ? doc.companies : []).forEach((c, i) => {
    const p = `companies[${i}]`;
    if (!c || typeof c !== 'object') return err(p, 'must be an object');
    if (typeof c.id !== 'string' || !/^[A-Za-z0-9_.-]{1,64}$/.test(c.id)) return err(`${p}.id`, 'letters, digits, dot, dash or underscore');
    if (i > 0 && companies.has(c.id) && c.id !== DEFAULT_COMPANY) err(`${p}.id`, `duplicate company id "${c.id}"`);
    if (typeof c.name !== 'string' || !c.name.trim()) err(`${p}.name`, 'required string');
    if (c.currency != null && (typeof c.currency !== 'string' || !CODE.test(c.currency))) err(`${p}.currency`, 'must be a three-letter upper-case code');
    companies.set(c.id, c);
  });

  // ---- split rows by company, remember the original index ----
  const parts = new Map();
  const part = (co) => {
    if (!parts.has(co)) parts.set(co, { accounts: [], journals: [], ai: [], ji: [] });
    return parts.get(co);
  };
  const owner = { accounts: new Map(), journals: new Map() };
  for (const kind of ['accounts', 'journals']) {
    doc[kind].forEach((row, i) => {
      const co = row && typeof row === 'object' && row.company != null ? row.company : DEFAULT_COMPANY;
      if (typeof co !== 'string' || !companies.has(co)) return err(`${kind}[${i}].company`, `company ${JSON.stringify(co)} is not declared in "companies"`);
      if (row && typeof row.id === 'string') {
        if (owner[kind].has(row.id) && owner[kind].get(row.id) !== co) err(`${kind}[${i}].id`, `${kind === 'accounts' ? 'account' : 'journal'} id "${row.id}" is used by two companies; ids are unique across the installation`);
        owner[kind].set(row.id, co);
      }
      const rest = row && typeof row === 'object' ? { ...row } : row;
      if (rest && typeof rest === 'object') delete rest.company;
      const b = part(co);
      b[kind].push(rest);
      b[kind === 'accounts' ? 'ai' : 'ji'].push(i);
    });
  }

  // ---- each company on its own ----
  const accountsOf = new Map();
  for (const [co, b] of parts) {
    const cur = companies.get(co).currency || doc.currency;
    const r = validateOne({ format: FORMAT, version: FORMAT_VERSION, currency: cur, accounts: b.accounts, journals: b.journals });
    const remap = (path) => path
      .replace(/^accounts\[(\d+)\]/, (m, n) => `accounts[${b.ai[Number(n)]}]`)
      .replace(/^journals\[(\d+)\]/, (m, n) => `journals[${b.ji[Number(n)]}]`);
    const label = (m) => (co === DEFAULT_COMPANY && !doc.companies ? m : `${m} (company "${co}")`);
    for (const f of r.errors) {
      let message = label(f.message);
      const mm = /^unknown account "(.*)"$/.exec(f.message);
      if (mm && owner.accounts.has(mm[1])) message = `account "${mm[1]}" belongs to company "${owner.accounts.get(mm[1])}"; an entry can only use its own company's accounts (company "${co}")`;
      errors.push({ path: remap(f.path), message });
    }
    for (const f of r.warnings) warnings.push({ path: remap(f.path), message: label(f.message) });
    accountsOf.set(co, new Map(b.accounts.filter((a) => a && typeof a.id === 'string').map((a) => [a.id, a])));
  }

  // ---- group chart ----
  const groups = new Map();
  if (doc.group_accounts !== undefined && !Array.isArray(doc.group_accounts)) err('group_accounts', 'must be an array');
  (Array.isArray(doc.group_accounts) ? doc.group_accounts : []).forEach((g, i) => {
    const p = `group_accounts[${i}]`;
    if (!g || typeof g !== 'object') return err(p, 'must be an object');
    if (typeof g.code !== 'string' || !g.code) return err(`${p}.code`, 'required string');
    if (groups.has(g.code)) err(`${p}.code`, `duplicate group account code "${g.code}"`);
    if (typeof g.name !== 'string' || !g.name) err(`${p}.name`, 'required string');
    if (!ACCOUNT_TYPES.includes(g.type)) err(`${p}.type`, `must be one of ${ACCOUNT_TYPES.join(', ')}`);
    groups.set(g.code, g);
  });

  // ---- mappings ----
  const mapped = new Set();
  if (doc.chart_maps !== undefined && !Array.isArray(doc.chart_maps)) err('chart_maps', 'must be an array');
  (Array.isArray(doc.chart_maps) ? doc.chart_maps : []).forEach((m, i) => {
    const p = `chart_maps[${i}]`;
    if (!m || typeof m !== 'object') return err(p, 'must be an object');
    if (typeof m.scheme !== 'string' || !/^[a-z][a-z0-9_-]*$/.test(m.scheme)) err(`${p}.scheme`, 'a lower-case scheme name');
    if (typeof m.company !== 'string' || !companies.has(m.company)) return err(`${p}.company`, `company ${JSON.stringify(m.company)} is not declared`);
    const acc = (accountsOf.get(m.company) || new Map()).get(m.account);
    if (!acc) return err(`${p}.account`, `unknown account "${m.account}" in company "${m.company}"`);
    const g = groups.get(m.group);
    if (!g) return err(`${p}.group`, `unknown group account "${m.group}"`);
    if (g.type !== acc.type) err(p, `a ${acc.type} account cannot map to the ${g.type} group account "${m.group}"`);
    const slot = `${m.scheme}|${m.company}|${m.account}`;
    if (mapped.has(slot)) err(p, `account "${m.account}" is mapped twice in scheme "${m.scheme}"`);
    mapped.add(slot);
  });

  // ---- rates ----
  if (doc.rates !== undefined && !Array.isArray(doc.rates)) err('rates', 'must be an array');
  const rateSlots = new Set();
  (Array.isArray(doc.rates) ? doc.rates : []).forEach((r, i) => {
    const p = `rates[${i}]`;
    if (!r || typeof r !== 'object') return err(p, 'must be an object');
    for (const k of ['from', 'to']) if (typeof r[k] !== 'string' || !CODE.test(r[k])) err(`${p}.${k}`, 'must be a three-letter upper-case code');
    if (r.from === r.to) err(p, 'a rate needs two different currencies');
    if (!RATE_KINDS.includes(r.kind)) err(`${p}.kind`, `must be one of ${RATE_KINDS.join(', ')}`);
    if (!validDate(r.date)) err(`${p}.date`, 'must be a real date, YYYY-MM-DD');
    if (!isDecimal(r.rate) || parse(r.rate) <= 0n) err(`${p}.rate`, 'must be a positive decimal string');
    const slot = `${r.from}${r.to}${r.kind}${r.date}`;
    if (rateSlots.has(slot)) err(p, 'the same currencies, kind and date appear twice');
    rateSlots.add(slot);
  });

  return { ok: errors.length === 0, errors, warnings };
}
