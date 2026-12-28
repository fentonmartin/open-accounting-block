<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Costing;

use OpenAccountingBlock\LedgerException;
use OpenAccountingBlock\Money;

/**
 * Units sold before the purchase that stocks them. They are priced at the time of the sale (at the fallback cost) and
 * flagged "oversold"; the posted sale is not restated behind anyone's back. Later, when stock has arrived, cover()
 * takes the missing units from the layers and returns the new cost, which the caller reposts at the sale's own date.
 *
 * Example: a line sells 8 units, the layers hold 5, the fallback is 70.00. The line costs 5 units from the layers plus
 * 3 x 70.00 and is flagged oversold with 3 short. A purchase of 10 arrives. cover() retakes the line: now all 8 come
 * from the layers, the cost changes, the flag goes. A line that was never short is not touched.
 */
final class Oversold
{
    /** "oversold" when layers did not cover the line, "covered" when they did, "none" when the line took nothing. */
    public static function status(Fifo $book, string $document, string $line): string
    {
        if ($book->uses($document, $line) === []) {
            return 'none';
        }
        return Money::parse($book->short($document, $line)) > 0 ? 'oversold' : 'covered';
    }

    /**
     * Retake every oversold line of a document from the layers as they are now.
     *
     * @param array<string,array{quantity:string,fallback:string}> $lines line id => units sold and fallback cost
     * @return array{lines:array<string,array{cost:string,short:string,status:string}>,total:string,covered:list<string>,still:list<string>,changed:bool}
     */
    public static function cover(Fifo $book, string $document, array $lines): array
    {
        $out = [];
        $covered = [];
        $still = [];
        $changed = false;
        $sum = 0;
        foreach ($lines as $id => $l) {
            $id = (string) $id;
            if (!isset($l['quantity'], $l['fallback'])) {
                throw new LedgerException('bad_amount', 'a line needs a quantity and a fallback cost');
            }
            $before = Money::parse($book->short($document, $id));
            $cost = $book->cost($document, $id);
            if ($before > 0) {
                $new = $book->take($document, $id, $l['quantity'], $l['fallback']);
                $changed = $changed || $new['cost'] !== $cost;
                $cost = $new['cost'];
                if (Money::parse($new['short']) < $before) {
                    $covered[] = $id;
                }
            }
            $status = self::status($book, $document, $id);
            if ($status === 'oversold') {
                $still[] = $id;
            }
            $out[$id] = ['cost' => $cost, 'short' => $book->short($document, $id), 'status' => $status];
            $sum = Money::add($sum, Money::parse($cost));
        }
        return ['lines' => $out, 'total' => Money::format(intdiv($sum + 5_000, 10_000) * 10_000, 2), 'covered' => $covered, 'still' => $still, 'changed' => $changed];
    }
}
