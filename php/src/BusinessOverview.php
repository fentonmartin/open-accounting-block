<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use DateTimeImmutable;

/**
 * The owner's view of a period: income, cost of goods, gross profit, expenses and net profit, set against the period
 * before (or the same period a year earlier), the biggest income and expense accounts, the last twelve months month by
 * month, and where the money stands at the end of the period.
 *
 * Example: in March a shop earned 5,000.00, its goods cost 3,000.00 and rent was 500.00. Gross profit is 2,000.00 (40.0%
 * of income), net profit 1,500.00 (30.0%). Set against February it shows whether March was better.
 *
 * Every figure comes from the posted entries, the same source as profit and loss, so the numbers agree with it. The
 * year-close entry is left out of the profit figures. Cost of goods is the account with the role "cogs". A whole
 * calendar month is compared with the whole month before, not with the same number of days. Balances are as at the end
 * of the period: cash and bank (the account with the role "cash" plus any account ids the caller lists), receivable,
 * payable, inventory, and the totals of assets and liabilities.
 */
final class BusinessOverview
{
    private const TOP = 8;

    /**
     * Options: from, to (YYYY-MM-DD, required), compare (none, previous or year; default previous), cash (extra account
     * ids counted as cash and bank).
     *
     * @return array<string,mixed>
     */
    public static function overview(Ledger|CompanyBooks $books, array $o): array
    {
        $from = self::date($o['from'] ?? null);
        $to = self::date($o['to'] ?? null);
        if ($from > $to) {
            throw new LedgerException('bad_option', 'the period starts after it ends');
        }
        $compare = $o['compare'] ?? 'previous';
        if (!in_array($compare, ['none', 'previous', 'year'], true)) {
            throw new LedgerException('bad_option', 'compare is none, previous or year');
        }
        $cash = array_map('strval', $o['cash'] ?? []);
        $f = new DateTimeImmutable($from);
        $t = new DateTimeImmutable($to);
        $cur = self::sums($books, $from, $to);
        $out = ['from' => $from, 'to' => $to, 'compare' => $compare, 'previous_from' => null, 'previous_to' => null,
            'current' => $cur['totals'], 'previous' => null,
            'top_income' => self::top($cur['accounts'], 'income'), 'top_expense' => self::top($cur['accounts'], 'expense'),
            'by_month' => self::byMonth($books, $t), 'balances' => self::balances($books, $to, $cash), 'previous_balances' => null];
        $pf = $pt = null;
        if ($compare === 'previous') {
            $wholeMonth = $f->format('d') === '01' && $t->format('Y-m') === $f->format('Y-m') && $t->format('d') === $t->format('t');
            if ($wholeMonth) {
                $pf = $f->modify('first day of previous month');
                $pt = $pf->modify('last day of this month');
            } else {
                $days = (int) $f->diff($t)->days + 1;
                $pt = $f->modify('-1 day');
                $pf = $pt->modify('-' . ($days - 1) . ' days');
            }
        } elseif ($compare === 'year') {
            $pf = self::yearBack($f);
            $pt = self::yearBack($t);
        }
        if ($pf !== null) {
            $out['previous_from'] = $pf->format('Y-m-d');
            $out['previous_to'] = $pt->format('Y-m-d');
            $out['previous'] = self::sums($books, $out['previous_from'], $out['previous_to'])['totals'];
            $out['previous_balances'] = self::balances($books, $out['previous_to'], $cash);
        }
        return $out;
    }

    /** One year earlier; 29 February becomes 28 February. */
    private static function yearBack(DateTimeImmutable $d): DateTimeImmutable
    {
        $y = (int) $d->format('Y') - 1;
        $m = (int) $d->format('n');
        $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m));
        return $first->setDate($y, $m, min((int) $d->format('j'), (int) $first->format('t')));
    }

    /** @return array{totals:array<string,?string>,accounts:list<array<string,mixed>>} */
    private static function sums(Ledger|CompanyBooks $books, string $from, string $to): array
    {
        $income = 0;
        $cogs = 0;
        $expense = 0;
        $accounts = [];
        foreach ($books->reportTotals($from, $to, false) as $r) {
            if ($r['type'] === 'income') {
                $n = $r['credit'] - $r['debit'];
                $income = Money::add($income, $n);
            } elseif ($r['type'] === 'expense') {
                $n = $r['debit'] - $r['credit'];
                if ($r['role'] === 'cogs') {
                    $cogs = Money::add($cogs, $n);
                } else {
                    $expense = Money::add($expense, $n);
                }
            } else {
                continue;
            }
            if ($n !== 0) {
                $accounts[] = ['code' => $r['code'], 'name' => $r['name'], 'type' => $r['type'], 'amount' => $n, 'cogs' => $r['role'] === 'cogs'];
            }
        }
        $gross = Money::add($income, -$cogs);
        $net = Money::add($gross, -$expense);
        return ['totals' => ['income' => Money::format($income), 'cogs' => Money::format($cogs), 'gross_profit' => Money::format($gross),
            'expense' => Money::format($expense), 'net_profit' => Money::format($net),
            'gross_margin' => SaleProfit::percent($gross, $income), 'net_margin' => SaleProfit::percent($net, $income)], 'accounts' => $accounts];
    }

    /** @return list<array{code:string,name:string,amount:string,cogs:bool}> */
    private static function top(array $accounts, string $type): array
    {
        $rows = array_values(array_filter($accounts, fn ($a) => $a['type'] === $type));
        usort($rows, fn ($a, $b) => [$b['amount'], $a['code']] <=> [$a['amount'], $b['code']]);
        return array_map(fn ($a) => ['code' => $a['code'], 'name' => $a['name'], 'amount' => Money::format($a['amount']), 'cogs' => $a['cogs']], array_slice($rows, 0, self::TOP));
    }

    /** Income, expense (cost of goods included) and net for each of the twelve months ending with the month of $to. */
    private static function byMonth(Ledger|CompanyBooks $books, DateTimeImmutable $to): array
    {
        $start = $to->modify('first day of this month')->modify('-11 months');
        $out = [];
        for ($i = 0; $i < 12; $i++) {
            $m = $start->modify("+$i months");
            $s = self::sums($books, $m->format('Y-m-d'), $m->format('Y-m-t'))['totals'];
            $exp = Money::add(Money::parse($s['cogs']), Money::parse($s['expense']));
            $out[] = ['month' => $m->format('Y-m'), 'income' => $s['income'], 'expense' => Money::format($exp), 'net' => $s['net_profit']];
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private static function balances(Ledger|CompanyBooks $books, string $at, array $cash): array
    {
        $t = ['cash_bank' => 0, 'receivable' => 0, 'payable' => 0, 'inventory' => 0, 'assets' => 0, 'liabilities' => 0];
        $list = [];
        foreach ($books->reportTotals(null, $at, true) as $r) {
            if ($r['type'] !== 'asset' && $r['type'] !== 'liability') {
                continue;
            }
            $asset = $r['type'] === 'asset';
            $b = $asset ? $r['debit'] - $r['credit'] : $r['credit'] - $r['debit'];
            $t[$asset ? 'assets' : 'liabilities'] = Money::add($t[$asset ? 'assets' : 'liabilities'], $b);
            if ($asset && ($r['role'] === 'cash' || in_array($r['id'], $cash, true))) {
                $t['cash_bank'] = Money::add($t['cash_bank'], $b);
                if ($b !== 0) {
                    $list[] = ['code' => $r['code'], 'name' => $r['name'], 'balance' => Money::format($b)];
                }
            } elseif (in_array($r['role'], ['receivable', 'payable', 'inventory'], true)) {
                $t[$r['role']] = Money::add($t[$r['role']], $b);
            }
        }
        return ['cash_accounts' => $list] + array_map(fn ($v) => Money::format($v), $t);
    }

    private static function date(mixed $d): string
    {
        if (!is_string($d) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) !== 1 || date('Y-m-d', (int) strtotime($d)) !== $d) {
            throw new LedgerException('bad_date', 'a date is YYYY-MM-DD');
        }
        return $d;
    }
}
