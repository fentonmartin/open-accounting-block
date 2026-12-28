// Exact decimal arithmetic for money. Amounts travel as strings ("1250.50"), never as floats.
// A value is held as a BigInt count of millionths (scale 6), the widest precision format v1 allows.

export const SCALE = 6;
const UNIT = 10n ** BigInt(SCALE);
const DECIMAL = /^-?\d+(\.\d{1,6})?$/;

/** True when `s` is a plain decimal string with at most 6 decimal places. */
export function isDecimal(s) {
  return typeof s === 'string' && DECIMAL.test(s);
}

/** Parse a decimal string to a BigInt number of millionths. Throws on anything else. */
export function parse(s) {
  if (!isDecimal(s)) throw new TypeError(`not a decimal string: ${JSON.stringify(s)}`);
  const neg = s.startsWith('-');
  const [whole, frac = ''] = (neg ? s.slice(1) : s).split('.');
  const v = BigInt(whole) * UNIT + BigInt(frac.padEnd(SCALE, '0'));
  return neg ? -v : v;
}

/** Format millionths back to a decimal string with `places` decimals (default 2, never fewer than needed). */
export function format(v, places = 2) {
  const neg = v < 0n;
  const abs = neg ? -v : v;
  const whole = abs / UNIT;
  let frac = String(abs % UNIT).padStart(SCALE, '0').replace(/0+$/, '');
  if (frac.length < places) frac = frac.padEnd(places, '0');
  return `${neg ? '-' : ''}${whole}${frac ? '.' + frac : ''}`;
}

export const ZERO = 0n;
