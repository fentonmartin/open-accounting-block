<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use PDO;

/**
 * The rate table used to translate a company's books into the group currency.
 *
 * A rate says: one unit of `from` is `rate` units of `to`, of one kind, on one date. Kinds: closing (assets and
 * liabilities), average (income and expense), historical (equity). Closing and average rates are looked up for the
 * exact report date: the accountant states them for that date. A historical rate is the latest one dated on or before
 * the report date. A missing rate is never guessed and never inverted: the lookup is refused with rate_missing.
 *
 * A rate is an integer of millionths, like money. Translation rounds half away from zero, once per account line.
 */
final class Rates
{
    public const KINDS = ['closing', 'average', 'historical'];

    public function __construct(private PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS rates (from_cur TEXT NOT NULL, to_cur TEXT NOT NULL, kind TEXT NOT NULL, date TEXT NOT NULL, rate INTEGER NOT NULL, PRIMARY KEY (from_cur, to_cur, kind, date))');
    }

    /** @param array{from:string,to:string,kind:string,date:string,rate:string} $r */
    public function set(array $r): void
    {
        foreach (['from', 'to'] as $k) {
            if (!isset($r[$k]) || !is_string($r[$k]) || preg_match('/^[A-Z]{3}$/', $r[$k]) !== 1) {
                throw new LedgerException('bad_option', "a rate needs $k as a three-letter currency code");
            }
        }
        if ($r['from'] === $r['to']) {
            throw new LedgerException('bad_option', 'a rate needs two different currencies');
        }
        if (!in_array($r['kind'] ?? null, self::KINDS, true)) {
            throw new LedgerException('bad_option', 'rate kind must be closing, average or historical');
        }
        if (!isset($r['date']) || !is_string($r['date']) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $r['date']) !== 1) {
            throw new LedgerException('bad_date', 'a rate date must be YYYY-MM-DD');
        }
        $v = Money::parse($r['rate'] ?? null);
        if ($v <= 0) {
            throw new LedgerException('bad_option', 'a rate must be greater than zero');
        }
        $this->db->prepare('INSERT OR REPLACE INTO rates (from_cur, to_cur, kind, date, rate) VALUES (?, ?, ?, ?, ?)')
            ->execute([$r['from'], $r['to'], $r['kind'], $r['date'], $v]);
    }

    /** @return array<int,array{from:string,to:string,kind:string,date:string,rate:string}> */
    public function all(): array
    {
        $out = [];
        foreach ($this->db->query('SELECT * FROM rates ORDER BY from_cur, to_cur, kind, date')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['from' => $r['from_cur'], 'to' => $r['to_cur'], 'kind' => $r['kind'], 'date' => $r['date'], 'rate' => Money::format((int) $r['rate'])];
        }
        return $out;
    }

    /** The rate in millionths for a kind at a date, or rate_missing. */
    public function lookup(string $from, string $to, string $kind, string $asOf): int
    {
        if ($kind === 'historical') {
            $st = $this->db->prepare('SELECT rate FROM rates WHERE from_cur = ? AND to_cur = ? AND kind = ? AND date <= ? ORDER BY date DESC LIMIT 1');
        } else {
            $st = $this->db->prepare('SELECT rate FROM rates WHERE from_cur = ? AND to_cur = ? AND kind = ? AND date = ?');
        }
        $st->execute([$from, $to, $kind, $asOf]);
        $v = $st->fetchColumn();
        if ($v === false) {
            throw new LedgerException('rate_missing', "no $kind rate $from to $to for $asOf");
        }
        return (int) $v;
    }

    /** Which rate kind translates an account type. */
    public static function kindFor(string $type): string
    {
        return match ($type) {
            'income', 'expense' => 'average',
            'equity' => 'historical',
            default => 'closing',
        };
    }

    /** Multiply an amount (millionths) by a rate (millionths), rounding half away from zero. Exact, no floats. */
    public static function convert(int $amount, int $rate): int
    {
        $neg = $amount < 0;
        $abs = $neg ? -$amount : $amount;
        $q = intdiv($abs, 1_000_000);
        $r = $abs % 1_000_000;
        $whole = $q * $rate;
        $part = intdiv($r * $rate + 500_000, 1_000_000);
        $v = $whole + $part;
        if (!is_int($whole) || !is_int($v)) {
            throw new LedgerException('bad_amount', 'translated amount too large');
        }
        return $neg ? -$v : $v;
    }
}
