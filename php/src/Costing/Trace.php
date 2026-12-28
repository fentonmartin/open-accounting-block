<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Costing;

use OpenAccountingBlock\LedgerException;
use OpenAccountingBlock\Money;

/**
 * Cost trace of one sale: the goods it sold, where each cost came from, the expenses linked to it and every entry it
 * produced. Read only; it posts nothing. It answers "does this sale's cost and posting hold together?".
 *
 * Where a line's cost comes from, first match wins: "service" (no stock, no cost), "manual" (a figure the caller
 * gave), "linked" (the cost of one named purchase), "layers" (taken from FIFO layers; units no layer covered are
 * listed with a null layer and the line is flagged oversold), "product_cost" (nothing was taken, so quantity times the
 * product cost).
 *
 * Flags on the whole sale: not_in_books (no entry), draft (an entry is still a draft), no_cost (goods but total cost
 * zero), oversold (some units are not covered by layers).
 */
final class Trace
{
    /**
     * @param list<array<string,mixed>> $lines    line, product, quantity, fallback; optional goods (default true), manual, linked {ref, cost}
     * @param list<array{ref:string,amount:string}> $expenses
     * @param list<array<string,mixed>> $entries  as returned by Sale::entriesOf
     * @return array{document:string,lines:list<array<string,mixed>>,cost:string,expenses:array{items:list<array<string,string>>,total:string},entries:list<array<string,mixed>>,flags:list<string>}
     */
    public static function sale(Fifo $book, string $document, array $lines, array $expenses, array $entries): array
    {
        $out = [];
        $total = 0;
        $flags = [];
        $goodsSeen = false;
        foreach ($lines as $l) {
            $id = (string) ($l['line'] ?? throw new LedgerException('bad_amount', 'a line needs an id'));
            $goods = ($l['goods'] ?? true) !== false;
            $row = ['line' => $id, 'product' => $l['product'] ?? '', 'quantity' => $l['quantity'], 'source' => 'service', 'cost' => null, 'layers' => [], 'short' => '0.000000'];
            if ($goods) {
                $goodsSeen = true;
                $uses = $book->uses($document, $id);
                if (isset($l['manual'])) {
                    $row['source'] = 'manual';
                    $cost = Money::parse($l['manual']);
                } elseif (isset($l['linked'])) {
                    $row['source'] = 'linked';
                    $row['purchase'] = $l['linked']['ref'];
                    $cost = Money::parse($l['linked']['cost']);
                } elseif ($uses !== []) {
                    $row['source'] = 'layers';
                    $row['layers'] = $uses;
                    $row['short'] = $book->short($document, $id);
                    $cost = Money::parse($book->cost($document, $id));
                } else {
                    $row['source'] = 'product_cost';
                    $cost = MovingAverage::round4(MovingAverage::mulDiv(Money::parse($l['quantity']), Money::parse($l['fallback']), 1_000_000));
                }
                if ($cost < 0) {
                    throw new LedgerException('bad_amount', 'a cost cannot be negative');
                }
                $row['cost'] = Money::format($cost, 4);
                $total = Money::add($total, $cost);
                if (Money::parse($row['short']) > 0 && !in_array('oversold', $flags, true)) {
                    $flags[] = 'oversold';
                }
            }
            $out[] = $row;
        }
        $spent = 0;
        $items = [];
        foreach ($expenses as $e) {
            $spent = Money::add($spent, Money::parse($e['amount']));
            $items[] = ['ref' => $e['ref'], 'amount' => Money::format(Money::parse($e['amount']), 2)];
        }
        if ($entries === []) {
            $flags[] = 'not_in_books';
        }
        foreach ($entries as $e) {
            if ($e['status'] === 'draft') {
                $flags[] = 'draft';
                break;
            }
        }
        if ($goodsSeen && $total <= 0) {
            $flags[] = 'no_cost';
        }
        return ['document' => $document, 'lines' => $out, 'cost' => Money::format(intdiv($total + 5_000, 10_000) * 10_000, 2),
            'expenses' => ['items' => $items, 'total' => Money::format($spent, 2)], 'entries' => $entries, 'flags' => $flags];
    }
}
