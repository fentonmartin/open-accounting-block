<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Costing;

use OpenAccountingBlock\LedgerException;
use OpenAccountingBlock\Money;

/**
 * The cost of a sale line (or a return line) whose units are batches or serials. Pure arithmetic on decimal strings:
 * it reads no database and posts nothing.
 *
 * A batch or a serial costs what it cost when it came in. Example: a line of 5 units with 3 from a batch at 100 and 2
 * from a batch at 200 costs 3 x 100 + 2 x 200 = 700, not 5 x the product cost.
 *
 * Rules:
 *  - Whatever the picks do not cover is priced at the product cost: a pick with no cost (null) covers nothing, and a
 *    line with no picks is all product cost. The result says how many units were left to the product cost (`rest`),
 *    so a caller that prices them another way (FIFO layers) can do so.
 *  - Picks never cover more than the line: they count in the order given until the quantity is reached.
 *  - A line that is not sold in the product's own unit (a box of 12, a pack) is priced at the product cost for the
 *    whole base quantity, because batches and serials are counted in the document's unit.
 *  - A serial is counted once however many times it is listed (an edited return logs it again).
 *  - On a return, serials count only when their number equals the line's quantity; one serial cannot stand for three
 *    units. Batches on a return are priced at their own cost like on a sale.
 * Cost keeps four decimals, half up, once at the end.
 */
final class BatchSerial
{
    private const UNIT = 1_000_000;

    /**
     * @param string $quantity    units on the line
     * @param string $productCost cost of one unit when nothing more specific is known
     * @param list<array{qty:string,cost:?string}> $batches
     * @param list<array{id:string,cost:?string}>  $serials
     * @return array{cost:string,covered:string,rest:string}
     */
    public static function price(string $quantity, string $productCost, array $batches, array $serials, bool $ownUnit = true, bool $isReturn = false): array
    {
        $q = Money::parse($quantity);
        $p = Money::parse($productCost);
        if ($q < 0 || $p < 0) {
            throw new LedgerException('bad_amount', 'quantity and cost cannot be negative');
        }
        $picks = [];
        if ($ownUnit) {
            foreach ($batches as $b) {
                $bq = Money::parse($b['qty']);
                if ($bq < 0) {
                    throw new LedgerException('bad_amount', 'batch quantity cannot be negative');
                }
                $picks[] = [$bq, ($b['cost'] ?? null) === null ? null : Money::parse($b['cost'])];
            }
            $seen = [];
            $sn = [];
            foreach ($serials as $s) {
                if (isset($seen[$s['id']])) {
                    continue;
                }
                $seen[$s['id']] = true;
                $sn[] = [self::UNIT, ($s['cost'] ?? null) === null ? null : Money::parse($s['cost'])];
            }
            if (!$isReturn || count($sn) * self::UNIT === $q) {
                $picks = array_merge($picks, $sn);
            }
        }
        $total = 0;
        $covered = 0;
        foreach ($picks as [$n, $c]) {
            if ($c === null || $covered >= $q) {
                continue;
            }
            $n = min($n, $q - $covered);
            $total = Money::add($total, MovingAverage::mulDiv($n, $c, self::UNIT));
            $covered += $n;
        }
        $rest = $q - $covered;
        $total = Money::add($total, MovingAverage::mulDiv($rest, $p, self::UNIT));
        return ['cost' => Money::format(MovingAverage::round4($total), 4), 'covered' => Money::format($covered, 6), 'rest' => Money::format($rest, 6)];
    }
}
