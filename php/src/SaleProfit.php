<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * Profit per sale, read from the books, so the figures always agree with profit and loss.
 *
 * Example: a sale of 1,000.00 whose goods cost 600.00 has a gross profit of 400.00. A return of 100.00 (with 60.00 of
 * goods back in stock) lowers sales to 900.00 and cost to 540.00, so gross profit is 360.00. A delivery bill of 20.00
 * booked against the sale and a commission of 10.00 leave a net profit of 330.00.
 *
 *     sales            income on the sale's entries, less the income on its returns' entries
 *   - cost of goods    expense on the account with the role "cogs", on the same entries
 *   - other            any other expense on the same entries (normally none)
 *   = gross profit
 *   - linked costs     expense on the entries of the expense documents tied to the sale
 *   - commission       an amount the caller gives; a commission posts nothing, so it is not in the books
 *   = net profit
 *
 * Which returns and expenses belong to the sale is a fact the caller holds, so it passes their document ids. Only
 * posted entries count, a withdrawn entry nets to zero with its reversal, and a return in a later month still lowers
 * the sale it belongs to. Payments touch only cash and receivables, so they never change a profit. Because every
 * figure is a sum over the same entries, the net profit of all sales plus their commissions equals the profit and loss of
 * the books when nothing else was booked.
 */
final class SaleProfit
{
    /**
     * @param array{returns?:list<string|int>,expenses?:list<string|int>,commission?:string} $links
     * @return array{sales:string,cost_of_goods:string,other_sale_costs:string,gross_profit:string,linked_costs:string,commission:string,net_profit:string,in_books:bool,margin:?string}
     */
    public static function figures(Ledger|CompanyBooks $books, string $saleId, array $links = []): array
    {
        $commission = array_key_exists('commission', $links) ? Money::parse($links['commission']) : 0;
        if ($commission < 0) {
            throw new LedgerException('bad_amount', 'a commission cannot be negative');
        }
        $sales = 0;
        $cogs = 0;
        $other = 0;
        $docs = [['sales', $saleId]];
        foreach ($links['returns'] ?? [] as $r) {
            $docs[] = ['sale_returns', (string) $r];
        }
        foreach ($docs as [$kind, $id]) {
            foreach ($books->sourceTotals($kind, $id) as $l) {
                if ($l['type'] === 'income') {
                    $sales = Money::add($sales, $l['credit'] - $l['debit']);
                } elseif ($l['type'] === 'expense') {
                    $n = $l['debit'] - $l['credit'];
                    if ($l['role'] === 'cogs') {
                        $cogs = Money::add($cogs, $n);
                    } else {
                        $other = Money::add($other, $n);
                    }
                }
            }
        }
        $linked = 0;
        foreach ($links['expenses'] ?? [] as $e) {
            foreach ($books->sourceTotals('expenses', (string) $e) as $l) {
                if ($l['type'] === 'expense') {
                    $linked = Money::add($linked, $l['debit'] - $l['credit']);
                }
            }
        }
        $gross = Money::add(Money::add($sales, -$cogs), -$other);
        $net = Money::add(Money::add($gross, -$linked), -$commission);
        $inBooks = false;
        foreach ($books->documentEntries('sales', $saleId) as $e) {
            if ($e['status'] === 'posted' && !$e['reversed']) {
                $inBooks = true;
            }
        }
        return ['sales' => Money::format($sales), 'cost_of_goods' => Money::format($cogs), 'other_sale_costs' => Money::format($other),
            'gross_profit' => Money::format($gross), 'linked_costs' => Money::format($linked), 'commission' => Money::format($commission),
            'net_profit' => Money::format($net), 'in_books' => $inBooks, 'margin' => self::percent($net, $sales)];
    }

    /** Part over whole as a percentage with one decimal, half away from zero; null when the whole is not above zero. */
    public static function percent(int $part, int $whole): ?string
    {
        if ($whole <= 0) {
            return null;
        }
        $t = \OpenAccountingBlock\Costing\MovingAverage::mulDiv(abs($part), 1000, $whole);
        return ($part < 0 && $t > 0 ? '-' : '') . intdiv($t, 10) . '.' . ($t % 10);
    }
}
