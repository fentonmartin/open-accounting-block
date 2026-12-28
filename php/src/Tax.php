<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use OpenAccountingBlock\Costing\MovingAverage;

/**
 * Tax reports: the tax summary and the tax-filing report.
 *
 * Tax summary. Example: two items at 10,000.00 with 11 percent on the line carry 2,200.00 of tax. The summary adds up
 * the tax of every document that moved stock in the period: completed sales and completed purchase returns are
 * "completed", received purchases and received sale returns are "received"; orders and pending documents do not count.
 * Output tax is sales less sale returns; input tax is purchases less purchase returns; net tax is output less input.
 *
 * The tax of one document is its own tax plus the tax of its lines, never more than its total (the same cap the sale
 * adapter applies, so the summary and the tax payable in the ledger cannot drift apart). The tax of a line is the
 * unit price after discount x quantity x rate / 100: the line amount is rounded half up to six decimals, then the tax
 * is rounded half up to six decimals. A discount is an amount per unit and cannot exceed the price. No float anywhere.
 *
 * Tax-filing report. Balances of the posting accounts for a period grouped by the account's tax code (the code the
 * localisation pack puts on the account). The amount is natural-sided: debit less credit for assets and expenses,
 * credit less debit for the rest. Accounts without a code are totalled apart as "untagged", so nothing is lost.
 * Subtotal formulas are data: each has a code, a label, a list `plus` and a list `minus` of tax codes.
 */
final class Tax
{
    private const UNIT = 1_000_000;
    private const MOVING = ['sale' => 'completed', 'sale_return' => 'received', 'purchase' => 'received', 'purchase_return' => 'completed'];

    /** Tax of one line in millionths. */
    public static function lineTax(array $line): int
    {
        $price = self::money($line, 'price');
        $discount = self::money($line, 'discount');
        if ($discount > $price) {
            throw new LedgerException('bad_amount', 'a discount cannot be more than the price');
        }
        $quantity = array_key_exists('quantity', $line) ? Money::parse($line['quantity']) : self::UNIT;
        $rate = self::money($line, 'rate');
        if ($quantity < 0) {
            throw new LedgerException('bad_amount', 'quantity cannot be negative');
        }
        $base = MovingAverage::mulDiv($price - $discount, $quantity, self::UNIT);
        return MovingAverage::mulDiv($base, $rate, 100 * self::UNIT);
    }

    /** Tax of one document in millionths: its own tax plus its lines, capped at the total. */
    public static function documentTax(array $doc): int
    {
        $total = self::money($doc, 'total');
        $tax = self::money($doc, 'tax');
        foreach ($doc['lines'] ?? [] as $line) {
            $tax = Money::add($tax, self::lineTax(is_array($line) ? $line : []));
        }
        return min($tax, $total);
    }

    /**
     * @param list<array<string,mixed>> $documents each: kind (sale, sale_return, purchase, purchase_return), status, date, total, tax?, lines?
     * @return array{taxable_sales:string,output_tax:string,taxable_purchases:string,input_tax:string,net_tax:string}
     */
    public static function summary(array $documents, ?string $from = null, ?string $to = null): array
    {
        $sum = ['sale' => [0, 0], 'sale_return' => [0, 0], 'purchase' => [0, 0], 'purchase_return' => [0, 0]];
        foreach ($documents as $d) {
            $kind = is_array($d) ? ($d['kind'] ?? null) : null;
            if (!is_string($kind) || !isset(self::MOVING[$kind])) {
                throw new LedgerException('bad_document', 'a tax document needs a kind: sale, sale_return, purchase or purchase_return');
            }
            $date = $d['date'] ?? null;
            if (!is_string($date) || preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $date) !== 1) {
                throw new LedgerException('bad_date', 'a tax document needs a date as YYYY-MM-DD');
            }
            $tax = self::documentTax($d);
            $total = self::money($d, 'total');
            if (($d['status'] ?? null) !== self::MOVING[$kind] || ($from !== null && $date < $from) || ($to !== null && $date > $to)) {
                continue;
            }
            $sum[$kind][0] = Money::add($sum[$kind][0], $total);
            $sum[$kind][1] = Money::add($sum[$kind][1], $tax);
        }
        $out = $sum['sale'][1] - $sum['sale_return'][1];
        $in = $sum['purchase'][1] - $sum['purchase_return'][1];
        return [
            'taxable_sales' => Money::format($sum['sale'][0] - $sum['sale_return'][0]),
            'output_tax' => Money::format($out),
            'taxable_purchases' => Money::format($sum['purchase'][0] - $sum['purchase_return'][0]),
            'input_tax' => Money::format($in),
            'net_tax' => Money::format($out - $in),
        ];
    }

    /**
     * The tax-filing report of one company's books.
     *
     * @param list<array{code:string,label?:string,plus?:list<string>,minus?:list<string>}> $formulas
     * @return array{codes:array<string,string>,untagged:string,formulas:array<string,string>}
     */
    public static function filing(Ledger|CompanyBooks $books, ?string $from = null, ?string $to = null, array $formulas = []): array
    {
        $codes = [];
        $untagged = 0;
        foreach ($books->periodTotals($from, $to) as $r) {
            $signed = in_array($r['type'], ['asset', 'expense'], true) ? $r['debit'] - $r['credit'] : $r['credit'] - $r['debit'];
            if ($r['tax_code'] === null || $r['tax_code'] === '') {
                $untagged = Money::add($untagged, $signed);
                continue;
            }
            $codes[$r['tax_code']] = Money::add($codes[$r['tax_code']] ?? 0, $signed);
        }
        ksort($codes, SORT_STRING);
        $done = [];
        foreach ($formulas as $f) {
            $code = is_array($f) ? ($f['code'] ?? null) : null;
            if (!is_string($code) || $code === '' || isset($done[$code])) {
                throw new LedgerException('bad_option', 'a formula needs its own code');
            }
            $v = 0;
            foreach (['plus' => 1, 'minus' => -1] as $side => $sign) {
                foreach ($f[$side] ?? [] as $operand) {
                    if (!is_string($operand) || !array_key_exists($operand, $codes)) {
                        throw new LedgerException('bad_option', "formula $code uses a tax code no account has: " . json_encode($operand));
                    }
                    $v = Money::add($v, $sign * $codes[$operand]);
                }
            }
            $done[$code] = $v;
        }
        return [
            'codes' => array_map(fn (int $v) => Money::format($v), $codes),
            'untagged' => Money::format($untagged),
            'formulas' => array_map(fn (int $v) => Money::format($v), $done),
        ];
    }

    private static function money(array $doc, string $key): int
    {
        if (!array_key_exists($key, $doc)) {
            if ($key === 'total' || $key === 'price' || $key === 'rate') {
                throw new LedgerException('bad_amount', "a tax $key is required");
            }
            return 0;
        }
        $v = Money::parse($doc[$key]);
        if ($v < 0) {
            throw new LedgerException('bad_amount', "$key cannot be negative");
        }
        return $v;
    }
}
