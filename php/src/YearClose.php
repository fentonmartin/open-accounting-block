<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * Year close: one balanced entry that zeroes every income and expense account of a year into retained earnings.
 *
 * Example: in 2026 a shop earned 3,000.00 and spent 800.00. The close debits sales 3,000.00, credits rent 800.00 and
 * credits retained earnings 2,200.00 (the account with the role "equity"). Every income and expense account ends the
 * year at zero, and the profit sits in equity. A loss goes the other way. An account on its unusual side, such as a
 * returns account that holds a debit, is closed too, so the entry always balances.
 *
 * A year is closed once. The entry has the key "year_close:YYYY" and the source kind "year_close", so a second call
 * changes nothing, and so that profit and loss and tax-filing totals leave it out while the balance sheet keeps it.
 * The entry is dated 31 December. Only posted entries of that year count; a year with no income or expense activity
 * posts nothing. The close is per company: use Ledger::company() to close another company's year.
 */
final class YearClose
{
    public const KIND = 'year_close';

    /**
     * @return array{status:string,entry:?string,net_profit:string} status is "closed", "already_closed" or "nothing"
     */
    public static function close(Ledger|CompanyBooks $books, int $year): array
    {
        if ($year < 1 || $year > 9999) {
            throw new LedgerException('bad_option', 'a year is four digits');
        }
        $y = sprintf('%04d', $year);
        $key = self::KIND . ':' . $y;
        $done = $books->journalByKey($key);
        if ($done !== null) {
            $net = 0;
            foreach ($books->sourceTotals(self::KIND, $y) as $l) {
                if ($l['type'] === 'equity') {
                    $net = Money::add($net, $l['credit'] - $l['debit']);
                }
            }
            return ['status' => 'already_closed', 'entry' => $done['id'], 'net_profit' => Money::format($net)];
        }
        $lines = [];
        $net = 0;
        foreach ($books->reportTotals("$y-01-01", "$y-12-31", false) as $r) {
            if (($r['type'] !== 'income' && $r['type'] !== 'expense') || $r['debit'] === $r['credit']) {
                continue;
            }
            $balance = $r['debit'] - $r['credit'];
            $net = Money::add($net, -$balance);
            $lines[] = ['account' => $r['id'], 'debit' => Money::format(max(0, -$balance)), 'credit' => Money::format(max(0, $balance)),
                'memo' => $r['type'] === 'income' ? 'Close income' : 'Close expense'];
        }
        if ($lines === []) {
            return ['status' => 'nothing', 'entry' => null, 'net_profit' => Money::format(0)];
        }
        $retained = $books->accountByRole('equity');
        if ($retained === null) {
            throw new LedgerException('role_missing', 'no account has the role equity');
        }
        $lines[] = ['account' => $retained['id'], 'debit' => Money::format(max(0, -$net)), 'credit' => Money::format(max(0, $net)),
            'memo' => $net >= 0 ? 'Transfer net profit' : 'Transfer net loss'];
        $r = $books->record(['key' => $key, 'date' => "$y-12-31", 'memo' => "Year-end closing $y", 'status' => 'posted',
            'source' => ['kind' => self::KIND, 'id' => $y], 'lines' => $lines]);
        return ['status' => 'closed', 'entry' => $r['id'], 'net_profit' => Money::format($net)];
    }
}
