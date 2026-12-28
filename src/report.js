// The first report of the engine: a trial balance from an exchange document. Drafts never count (spec/concepts.md, section 3).
import { parse, format, ZERO } from './decimal.js';

/**
 * Trial balance as of a date (inclusive). Returns rows per account with debit and credit totals and the net balance,
 * plus the grand totals. `asOf` is optional (YYYY-MM-DD); without it every posted entry counts.
 */
export function trialBalance(doc, asOf) {
  const totals = new Map();
  for (const j of doc.journals) {
    if (j.status !== 'posted') continue;
    if (asOf && j.date > asOf) continue;
    for (const l of j.lines) {
      const t = totals.get(l.account) || { debit: ZERO, credit: ZERO };
      t.debit += parse(l.debit);
      t.credit += parse(l.credit);
      totals.set(l.account, t);
    }
  }
  const rows = [];
  let debit = ZERO;
  let credit = ZERO;
  for (const a of doc.accounts) {
    const t = totals.get(a.id);
    if (!t) continue;
    const net = t.debit - t.credit;
    rows.push({ code: a.code, name: a.name, type: a.type, debit: format(t.debit), credit: format(t.credit), balance: format(net) });
    debit += t.debit;
    credit += t.credit;
  }
  rows.sort((x, y) => (x.code < y.code ? -1 : x.code > y.code ? 1 : 0));
  return { rows, debit: format(debit), credit: format(credit), balanced: debit === credit };
}
