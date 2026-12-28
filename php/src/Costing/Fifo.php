<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Costing;

use OpenAccountingBlock\LedgerException;
use OpenAccountingBlock\Money;

/**
 * First in, first out cost, as an in-memory book of layers. It reads no database and posts nothing: the caller feeds
 * it receipts and sales and gets costs back.
 *
 * A layer is one receipt of one product: a quantity and the cost of one unit. A sale takes the oldest layers first
 * (take()) and the book writes down what it took, so that
 *  - release() gives a sale's units back when the sale is edited or deleted;
 *  - restore() puts the units of a return into the layers the sale took them from, the most recently taken first, and
 *    prices them at what they cost then;
 *  - units no layer covers are priced at a fallback cost the caller gives (the product's own cost).
 *
 * Example: layer A has 10 units at 6000, layer B has 10 at 8000. A sale of 15 takes 10 from A and 5 from B:
 * 10 x 6000 + 5 x 8000 = 100000.
 *
 * A receipt that is edited or deleted after some of it was sold keeps the cost of its layer; only the units still
 * unsold change (receive() again with the same id; remove()).
 * Quantities and costs take up to six decimals. A cost keeps four decimals, half up, once per step. Nothing is a float.
 */
final class Fifo
{
    private const UNIT = 1_000_000;

    /** @var array<string,array{qty:int,left:int,cost:int,date:string,seq:int}> */
    private array $layers = [];
    /** @var array<string,list<array{layer:?string,qty:int,cost:int,back:int}>> */
    private array $uses = [];
    private int $seq = 0;

    /**
     * A receipt comes in, or an existing receipt is edited. Layers are taken oldest first by date, then by the order
     * they were added; a layer without a date comes after dated ones only by that order.
     */
    public function receive(string $layer, string $quantity, string $cost, string $date = ''): void
    {
        $q = Money::parse($quantity);
        $c = Money::parse($cost);
        if ($q < 0 || $c < 0) {
            throw new LedgerException('bad_amount', 'quantity and cost cannot be negative');
        }
        $old = $this->layers[$layer] ?? null;
        if ($old === null) {
            $this->layers[$layer] = ['qty' => $q, 'left' => $q, 'cost' => $c, 'date' => $date, 'seq' => $this->seq++];
            return;
        }
        $used = $old['qty'] - $old['left'];
        if ($used === 0) {
            $this->layers[$layer] = ['qty' => $q, 'left' => $q, 'cost' => $c, 'date' => $date, 'seq' => $old['seq']];
            return;
        }
        // Part was sold: the cost stays, only the unsold units change.
        $this->layers[$layer]['qty'] = $q;
        $this->layers[$layer]['left'] = max($q - $used, 0);
    }

    /** A receipt is deleted. A layer nobody sold from goes away; one that was sold from is closed (nothing left to take). */
    public function remove(string $layer): void
    {
        $l = $this->layers[$layer] ?? null;
        if ($l === null) {
            return;
        }
        if ($l['qty'] === $l['left']) {
            unset($this->layers[$layer]);
            return;
        }
        $this->layers[$layer]['left'] = 0;
    }

    /** Units still in a layer, four decimals not applied: the quantity as a decimal string. */
    public function left(string $layer): string
    {
        return Money::format($this->layers[$layer]['left'] ?? 0, 6);
    }

    /**
     * A sale line takes `$quantity` units from the oldest layers. Taking again for the same line first gives back what
     * that line took before, so an edit is one call.
     *
     * @return array{cost:string,covered:string,short:string} the cost of what was taken, the units layers covered,
     *         and the units they did not (priced at `$fallbackCost`)
     */
    public function take(string $document, string $line, string $quantity, string $fallbackCost): array
    {
        $want = Money::parse($quantity);
        $fallback = Money::parse($fallbackCost);
        if ($want < 0 || $fallback < 0) {
            throw new LedgerException('bad_amount', 'quantity and cost cannot be negative');
        }
        $this->release($document, $line);
        $order = $this->layers;
        uasort($order, static fn (array $a, array $b): int => [$a['date'], $a['seq']] <=> [$b['date'], $b['seq']]);
        $total = 0;
        $covered = 0;
        $uses = [];
        foreach ($order as $id => $l) {
            if ($want <= 0) {
                break;
            }
            $n = min($want, $l['left']);
            if ($n <= 0) {
                continue;
            }
            $cost = MovingAverage::mulDiv($n, $l['cost'], self::UNIT);
            $this->layers[$id]['left'] -= $n;
            $uses[] = ['layer' => $id, 'qty' => $n, 'cost' => $cost, 'back' => 0];
            $total = Money::add($total, $cost);
            $covered += $n;
            $want -= $n;
        }
        if ($want > 0) {
            $cost = MovingAverage::mulDiv($want, $fallback, self::UNIT);
            $uses[] = ['layer' => null, 'qty' => $want, 'cost' => $cost, 'back' => 0];
            $total = Money::add($total, $cost);
        }
        $this->uses[$document . '|' . $line] = $uses;
        return ['cost' => Money::format(MovingAverage::round4($total), 4), 'covered' => Money::format($covered, 6), 'short' => Money::format(max($want, 0), 6)];
    }

    /** A sale line is edited away or deleted: its units go back into the layers they came from. */
    public function release(string $document, string $line): void
    {
        foreach ($this->uses[$document . '|' . $line] ?? [] as $u) {
            if ($u['layer'] !== null && isset($this->layers[$u['layer']])) {
                $this->layers[$u['layer']]['left'] += $u['qty'] - $u['back'];
            }
        }
        unset($this->uses[$document . '|' . $line]);
    }

    /**
     * A return of `$quantity` units of a sale line. The units go back into the layers the sale took them from, the
     * most recently taken first, and are priced at what they cost then. More than the sale took is ignored. Returning
     * the same line twice never gives back more than the sale took.
     *
     * @return array{cost:string,restored:string}
     */
    public function restore(string $document, string $line, string $quantity): array
    {
        $want = Money::parse($quantity);
        if ($want < 0) {
            throw new LedgerException('bad_amount', 'quantity cannot be negative');
        }
        $key = $document . '|' . $line;
        $total = 0;
        $done = 0;
        foreach (array_reverse(array_keys($this->uses[$key] ?? [])) as $i) {
            $u = $this->uses[$key][$i];
            $n = min($want, $u['qty'] - $u['back']);
            if ($n <= 0) {
                continue;
            }
            $total = Money::add($total, MovingAverage::mulDiv($n, MovingAverage::mulDiv($u['cost'], self::UNIT, $u['qty']), self::UNIT));
            if ($u['layer'] !== null && isset($this->layers[$u['layer']])) {
                $this->layers[$u['layer']]['left'] += $n;
            }
            $this->uses[$key][$i]['back'] += $n;
            $done += $n;
            $want -= $n;
        }
        return ['cost' => Money::format(MovingAverage::round4($total), 4), 'restored' => Money::format($done, 6)];
    }

    /**
     * What a sale line took: one row per layer, plus one row with a null layer for units no layer covered (priced at
     * the fallback). Empty when the line never took anything.
     *
     * @return list<array{layer:?string,quantity:string,cost:string}>
     */
    public function uses(string $document, string $line): array
    {
        $out = [];
        foreach ($this->uses[$document . '|' . $line] ?? [] as $u) {
            $out[] = ['layer' => $u['layer'], 'quantity' => Money::format($u['qty'], 6), 'cost' => Money::format($u['cost'], 4)];
        }
        return $out;
    }

    /** Units of a sale line that no layer covered, as a decimal string (zero when it was fully covered or never took). */
    public function short(string $document, string $line): string
    {
        $n = 0;
        foreach ($this->uses[$document . '|' . $line] ?? [] as $u) {
            if ($u['layer'] === null) {
                $n += $u['qty'];
            }
        }
        return Money::format($n, 6);
    }

    /** The cost a sale line took, four decimals. */
    public function cost(string $document, string $line): string
    {
        $t = 0;
        foreach ($this->uses[$document . '|' . $line] ?? [] as $u) {
            $t = Money::add($t, $u['cost']);
        }
        return Money::format($t, 4);
    }
}
