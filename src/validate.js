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
 * Check an exchange document. Returns { ok, errors, warnings }. Every finding is { path, message }.
 * Errors make a file unsafe to import; warnings are worth a look but do not block.
 */
export function validate(doc) {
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
