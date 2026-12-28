<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Costing;

use OpenAccountingBlock\LedgerException;
use OpenAccountingBlock\Money;

/**
 * The cost a posted sale line was posted at, and how to fill in a line that was posted at zero. Pure arithmetic on
 * decimal strings: it reads no database and posts nothing.
 *
 * Each line keeps the cost it was posted at (its snapshot). A later change of the product cost never restates a sale:
 * the snapshot is what the books hold. The one correction allowed is for a line posted at zero because the product
 * had no cost yet. Example: a sale of two lines was posted with line 1 at 50.00 and line 2 at 0, and today line 2
 * costs 120.00. recalculate() gives line 1 = 50.00 (kept, though it costs 70.00 today) and line 2 = 120.00, total
 * 170.00. Calling it again changes nothing, because no line is at zero any more.
 *
 * A line with no snapshot at all (null) is unknown: it is kept as it is and listed, never guessed. A line that is not
 * in the posted snapshot is new and takes today's cost. The total is summed in millionths and rounded once to two
 * decimals, half up, like every posted amount.
 */
final class PostedCost
{
    /**
     * @param array<string,?string> $posted line id => cost it was posted at (null: no snapshot)
     * @param array<string,string>  $today  line id => cost today, for every line
     * @return array{lines:array<string,?string>,total:string,filled:list<string>,unknown:list<string>,changed:bool}
     */
    public static function recalculate(array $posted, array $today): array
    {
        $lines = [];
        $filled = [];
        $unknown = [];
        foreach ($today as $id => $cost) {
            $id = (string) $id;
            Money::parse($cost);
            if (!array_key_exists($id, $posted)) {
                $lines[$id] = $cost;
                $filled[] = $id;
                continue;
            }
            if ($posted[$id] === null) {
                $lines[$id] = null;
                $unknown[] = $id;
                continue;
            }
            if (Money::parse($posted[$id]) < 0) {
                throw new LedgerException('bad_amount', 'a posted cost cannot be negative');
            }
            if (Money::parse($posted[$id]) === 0 && Money::parse($cost) > 0) {
                $lines[$id] = $cost;
                $filled[] = $id;
                continue;
            }
            $lines[$id] = $posted[$id];
        }
        // a line posted but no longer on the document is gone; its cost leaves with it
        $sum = 0;
        foreach ($lines as $c) {
            $sum = Money::add($sum, $c === null ? 0 : Money::parse($c));
        }
        return ['lines' => $lines, 'total' => self::cents($sum), 'filled' => $filled, 'unknown' => $unknown, 'changed' => $filled !== []];
    }

    /** Millionths to two decimals, half up. */
    private static function cents(int $v): string
    {
        return Money::format(intdiv($v + 5_000, 10_000) * 10_000, 2);
    }
}
