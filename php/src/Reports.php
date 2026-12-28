<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * Financial statements: profit and loss, and the balance sheet. Both read posted entries only, in exact money.
 *
 * Example: a shop is funded with 10,000.00, sells for 3,000.00 and pays 800.00 rent. Profit and loss for the period is
 * income 3,000.00 less expense 800.00 = 2,200.00. The balance sheet then shows cash 12,200.00 against capital
 * 10,000.00 plus the profit of the year, 2,200.00.
 *
 * The year-close entry (an entry whose source kind is "year_close") moves the profit of a year into equity. Profit and
 * loss leaves it out, otherwise a closed year would show zero. The balance sheet counts it: after the close the profit
 * sits in an equity account and "current_year_profit" only holds what is not closed yet, so assets always equal
 * liabilities plus equity plus current_year_profit.
 *
 * Profit and loss lists the income and expense accounts that moved. The balance sheet lists every active posting
 * asset, liability and equity account, zero included, and an inactive account only when it holds a balance.
 * Amounts are natural-sided: income, liabilities and equity are credit less debit, assets and expenses debit less credit.
 */
final class Reports
{
    /** @return array{from:string,to:string,income:array<string,string>,expense:array<string,string>,total_income:string,total_expense:string,net_profit:string,names:array<string,string>} */
    public static function profitAndLoss(Ledger|CompanyBooks $books, string $from, string $to): array
    {
        self::date($from);
        self::date($to);
        if ($from > $to) {
            throw new LedgerException('bad_option', 'the period starts after it ends');
        }
        $income = [];
        $expense = [];
        $names = [];
        $ti = 0;
        $te = 0;
        foreach ($books->reportTotals($from, $to, false) as $r) {
            if ($r['debit'] === 0 && $r['credit'] === 0) {
                continue;
            }
            if ($r['type'] === 'income') {
                $n = $r['credit'] - $r['debit'];
                $income[$r['code']] = Money::format($n);
                $ti = Money::add($ti, $n);
            } elseif ($r['type'] === 'expense') {
                $n = $r['debit'] - $r['credit'];
                $expense[$r['code']] = Money::format($n);
                $te = Money::add($te, $n);
            } else {
                continue;
            }
            $names[$r['code']] = $r['name'];
        }
        return ['from' => $from, 'to' => $to, 'income' => $income, 'expense' => $expense,
            'total_income' => Money::format($ti), 'total_expense' => Money::format($te), 'net_profit' => Money::format($ti - $te), 'names' => $names];
    }

    /** @return array<string,mixed> */
    public static function balanceSheet(Ledger|CompanyBooks $books, string $asOf): array
    {
        self::date($asOf);
        $out = ['assets' => [], 'liabilities' => [], 'equity' => []];
        $names = [];
        $tot = ['asset' => 0, 'liability' => 0, 'equity' => 0];
        $profit = 0;
        foreach ($books->reportTotals(null, $asOf, true) as $r) {
            $net = $r['debit'] - $r['credit'];
            if ($r['type'] === 'income') {
                $profit = Money::add($profit, -$net);
                continue;
            }
            if ($r['type'] === 'expense') {
                $profit = Money::add($profit, -$net);
                continue;
            }
            if (!$r['active'] && $net === 0) {
                continue;
            }
            $bucket = ['asset' => 'assets', 'liability' => 'liabilities', 'equity' => 'equity'][$r['type']] ?? null;
            if ($bucket === null) {
                continue;
            }
            $v = $r['type'] === 'asset' ? $net : -$net;
            $out[$bucket][$r['code']] = Money::format($v);
            $names[$r['code']] = $r['name'];
            $tot[$r['type']] = Money::add($tot[$r['type']], $v);
        }
        $equity = Money::add($tot['equity'], $profit);
        return $out + ['as_of' => $asOf, 'current_year_profit' => Money::format($profit),
            'total_assets' => Money::format($tot['asset']), 'total_liabilities' => Money::format($tot['liability']),
            'total_equity' => Money::format($equity), 'balanced' => $tot['asset'] === $tot['liability'] + $equity, 'names' => $names];
    }

    /** Plain-text rendering of a profit and loss or balance sheet result, for a terminal or an email. */
    public static function text(array $report): string
    {
        $names = $report['names'] ?? [];
        $lines = [];
        $section = function (string $title, array $rows) use (&$lines, $names): void {
            $lines[] = $title;
            foreach ($rows as $code => $amount) {
                $lines[] = sprintf('  %-6s %-28s %16s', $code, $names[$code] ?? '', $amount);
            }
        };
        $total = fn (string $label, string $amount) => sprintf('  %-35s %16s', $label, $amount);
        if (isset($report['net_profit'])) {
            $lines[] = 'Profit and loss ' . $report['from'] . ' to ' . $report['to'];
            $section('Income', $report['income']);
            $lines[] = $total('Total income', $report['total_income']);
            $section('Expense', $report['expense']);
            $lines[] = $total('Total expense', $report['total_expense']);
            $lines[] = $total('Net profit', $report['net_profit']);
        } else {
            $lines[] = 'Balance sheet as of ' . $report['as_of'];
            $section('Assets', $report['assets']);
            $lines[] = $total('Total assets', $report['total_assets']);
            $section('Liabilities', $report['liabilities']);
            $lines[] = $total('Total liabilities', $report['total_liabilities']);
            $section('Equity', $report['equity']);
            $lines[] = $total('Profit of the year, not closed', $report['current_year_profit']);
            $lines[] = $total('Total equity', $report['total_equity']);
        }
        return implode("\n", $lines) . "\n";
    }

    private static function date(string $d): void
    {
        $t = \DateTimeImmutable::createFromFormat('!Y-m-d', $d);
        if ($t === false || $t->format('Y-m-d') !== $d) {
            throw new LedgerException('bad_date', 'date must be a real date, YYYY-MM-DD');
        }
    }
}
