<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * Exact money. Amounts travel as decimal strings ("1250.50"); inside, an amount is an integer count of millionths
 * (six decimal places, the widest the exchange format allows). No floats anywhere.
 * An amount must fit a 64-bit integer: up to 9,223,372,036,854.775807.
 */
final class Money
{
    public const SCALE = 6;
    private const UNIT = 1_000_000;

    public static function isDecimal(mixed $s): bool
    {
        return is_string($s) && preg_match('/^-?\d+(\.\d{1,6})?$/', $s) === 1;
    }

    /** Parse a decimal string to millionths. Throws on anything else, or on overflow. */
    public static function parse(mixed $s): int
    {
        if (!self::isDecimal($s)) {
            throw new LedgerException('bad_amount', 'not a decimal string: ' . json_encode($s));
        }
        $neg = $s[0] === '-';
        $abs = $neg ? substr($s, 1) : $s;
        [$whole, $frac] = array_pad(explode('.', $abs, 2), 2, '');
        $whole = ltrim($whole, '0');
        if (strlen($whole) > 13) {
            throw new LedgerException('bad_amount', 'amount too large');
        }
        $scaled = ($whole === '' ? 0 : (int) $whole) * self::UNIT;
        if (!is_int($scaled)) {
            throw new LedgerException('bad_amount', 'amount too large');
        }
        $v = $scaled + (int) str_pad($frac, self::SCALE, '0');
        if (!is_int($v) || $v < 0) {
            throw new LedgerException('bad_amount', 'amount too large');
        }
        return $neg ? -$v : $v;
    }

    /** Format millionths as a decimal string with at least `$places` decimals. */
    public static function format(int $v, int $places = 2): string
    {
        $neg = $v < 0;
        $abs = $neg ? -$v : $v;
        $whole = intdiv($abs, self::UNIT);
        $frac = rtrim(str_pad((string) ($abs % self::UNIT), self::SCALE, '0', STR_PAD_LEFT), '0');
        if (strlen($frac) < $places) {
            $frac = str_pad($frac, $places, '0');
        }
        return ($neg ? '-' : '') . $whole . ($frac !== '' ? '.' . $frac : '');
    }

    /** Add two amounts, refusing to wrap around. */
    public static function add(int $a, int $b): int
    {
        $r = $a + $b;
        if (!is_int($r)) {
            throw new LedgerException('bad_amount', 'sum too large');
        }
        return $r;
    }
}
