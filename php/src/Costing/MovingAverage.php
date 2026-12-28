<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Costing;

use OpenAccountingBlock\LedgerException;
use OpenAccountingBlock\Money;

/**
 * Moving average cost, as pure arithmetic on decimal strings. It reads no database and posts nothing: the caller
 * brings the stock on hand and the current cost, and gets the new cost back.
 *
 * Example: 10 units on hand at 6000, then 10 more received at 8000. The new cost is
 * (10 x 6000 + 10 x 8000) / (10 + 10) = 7000.
 *
 * Rules:
 *  - Stock below zero is not counted (it counts as zero).
 *  - A cost of zero means "not known yet": the first priced receipt sets the cost outright.
 *  - A free line (price zero), a line without quantity and a service change nothing.
 *  - The price of a purchase line is its landed cost (landed()): the document's discount, tax and shipping shared
 *    over its lines in proportion to their value.
 *  - Editing or deleting a receipt (revise()) takes the old lines out of the average and puts the new ones in, but only
 *    while the old units are still in stock. Once part of them is sold the mix cannot be undone: the cost is left as
 *    it was and the new lines are not added either.
 *  - A cost keeps four decimals, rounded half up once at the end of each step.
 * Quantities and prices take up to six decimals. Nothing is a float.
 */
final class MovingAverage
{
    private const UNIT = 1_000_000;

    /**
     * Stock comes in: the new cost. Call it before the received units are added to the stock. A service changes nothing.
     *
     * @return string the cost with four decimals
     */
    public static function receive(string $onHand, string $cost, string $quantity, string $price, bool $service = false): string
    {
        $c = self::step(max(Money::parse($onHand), 0), Money::parse($cost), Money::parse($quantity), Money::parse($price), $service)[0];
        return Money::format(self::round4($c), 4);
    }

    /**
     * A received purchase is edited or deleted: take the old lines out and put the new lines in. `$old` and `$new` are
     * lists of lines `{quantity, price, service?}`. A delete passes no new lines; a purchase that becomes received passes
     * no old ones. Call it before the stock moves, so `$onHand` still holds the old receipt.
     *
     * @param list<array{quantity:string,price:string,service?:bool}> $old
     * @param list<array{quantity:string,price:string,service?:bool}> $new
     * @return string the cost with four decimals
     */
    public static function revise(string $onHand, string $cost, array $old, array $new): string
    {
        $h = max(Money::parse($onHand), 0);
        $c = Money::parse($cost);
        $start = $c;
        foreach ($old as $line) {
            [$q, $p] = self::line($line);
            if ($q <= 0 || $p <= 0 || !empty($line['service'])) {
                continue;
            }
            $left = $h - $q;
            $value = self::mulDiv($h, $c, self::UNIT) - self::mulDiv($q, $p, self::UNIT);
            if ($c <= 0 || $left <= 0 || $value <= 0) {
                return Money::format(self::round4($start), 4);
            }
            $c = self::mulDiv($value, self::UNIT, $left);
            $h = $left;
        }
        foreach ($new as $line) {
            [$q, $p] = self::line($line);
            [$c, $h] = self::step($h, $c, $q, $p, !empty($line['service']));
        }
        return Money::format(self::round4($c), 4);
    }

    /**
     * What one unit of a purchase line cost once the document's discount, tax and shipping are shared over its lines
     * in proportion to their value: the line's share of the grand total, divided by its quantity. When there is nothing
     * to share (a zero total or quantity) the stated unit cost is returned.
     *
     * @param list<string> $lineTotals the totals of all lines of the document
     * @return string the cost with four decimals
     */
    public static function landed(string $unitCost, string $lineTotal, string $quantity, ?string $grandTotal, array $lineTotals): string
    {
        $line = Money::parse($lineTotal);
        $q = Money::parse($quantity);
        $grand = $grandTotal === null ? 0 : Money::parse($grandTotal);
        $sum = 0;
        foreach ($lineTotals as $t) {
            $sum = Money::add($sum, Money::parse($t));
        }
        if ($line <= 0 || $q <= 0 || $sum <= 0 || $grand <= 0) {
            return Money::format(self::round4(Money::parse($unitCost)), 4);
        }
        $share = self::mulDiv($line, $grand, $sum);
        return Money::format(self::round4(self::mulDiv($share, self::UNIT, $q)), 4);
    }

    /** @return array{0:int,1:int} the new cost and the new stock, in millionths */
    private static function step(int $h, int $c, int $q, int $p, bool $service): array
    {
        if ($service || $q <= 0 || $p <= 0) {
            return [$c, $h];
        }
        if ($c <= 0) {
            return [$p, $h + $q];
        }
        $value = Money::add(self::mulDiv($h, $c, self::UNIT), self::mulDiv($q, $p, self::UNIT));
        return [self::mulDiv($value, self::UNIT, $h + $q), $h + $q];
    }

    /** @return array{0:int,1:int} */
    private static function line(array $line): array
    {
        return [Money::parse($line['quantity'] ?? null), Money::parse($line['price'] ?? null)];
    }

    /**
     * a x b / c for non-negative numbers, rounded half up. The product is never formed (it can pass 64 bits): the
     * quotient and remainder are built bit by bit, so the result is exact whenever it fits.
     */
    private static function mulDiv(int $a, int $b, int $c): int
    {
        if ($a < 0 || $b < 0 || $c <= 0 || $c > intdiv(PHP_INT_MAX, 2)) {
            throw new LedgerException('bad_amount', 'cost calculation out of range');
        }
        $qa = intdiv($a, $c);
        $ra = $a % $c;
        $q = 0;
        $r = 0;
        for ($bit = 62; $bit >= 0; $bit--) {
            // double what has been built so far
            if ($q > intdiv(PHP_INT_MAX, 2)) {
                throw new LedgerException('bad_amount', 'cost calculation too large');
            }
            $q *= 2;
            $r *= 2;
            if ($r >= $c) {
                $r -= $c;
                $q++;
            }
            if (($b >> $bit) & 1) {
                $q = Money::add($q, $qa);
                $r += $ra;
                if ($r >= $c) {
                    $r -= $c;
                    $q = Money::add($q, 1);
                }
            }
        }
        return $r >= $c - $r ? Money::add($q, 1) : $q;
    }

    /** Millionths to four decimals, half up. */
    private static function round4(int $v): int
    {
        return $v <= 0 ? 0 : intdiv($v + 50, 100) * 100;
    }
}
