<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * Fixed assets in the ledger: what each step of an asset's life posts, as entries for the document layer.
 *
 * Example: a machine costs 12,000.00, lasts 12 months, no scrap value. It is bought on credit: debit the fixed asset,
 * credit payable. Paying the supplier debits payable and credits the bank. Every month-end it loses 1,000.00:
 * debit depreciation expense, credit accumulated depreciation (a deduction from the asset). After 5 months the
 * machine is sold for 9,000.00: the books hold it at 7,000.00, so the sale makes a gain of 2,000.00.
 *
 * Steps (Assets::entries), each its own kind of document:
 *  - acquire    (assets)            Dr fixed asset / Cr payable             an asset bought, in service
 *  - cost       (asset_costs)       Dr construction in progress / Cr payable    a cost piled on an asset being built (no depreciation)
 *  - in_service (asset_in_service)  Dr fixed asset / Cr construction in progress   the total moves when it is ready; depreciation starts then
 *  - payment    (asset_payments)    Dr payable / Cr the paying account
 *  - opening    (asset_openings)    an asset that predates the ledger: Dr fixed asset / Cr equity for the cost, and a second
 *                                   entry Dr equity / Cr accumulated depreciation for what it had worn out by the date. One
 *                                   document per asset (its id), so it is added once.
 *  - dispose    (asset_disposals)   one entry: Cr fixed asset (cost), Dr accumulated depreciation, Dr the account that got the
 *                                   proceeds (else cash), and the difference to the gain or loss role. Depreciation to the
 *                                   date not yet charged is charged inside the entry. One document per asset.
 * Monthly depreciation: Assets::depreciate(), kind asset_depreciation, one document per asset and month.
 *
 * Asset fields in $d: id, cost, salvage (default 0), life_months, method (straight_line or none), start (the day
 * depreciation counts from), accounts (optional: asset, accumulated, expense account ids of the asset's category; a
 * missing one falls back to the roles fixed_asset, accumulated_depreciation, depreciation_expense).
 *
 * Straight line: accumulated = (cost - salvage) x whole months / life, whole months counted from start (a month counts when
 * the same day of the month is reached), never above the life, rounded half up to the cent, never above cost - salvage.
 * Because each month is charged as "accumulated to the month end, less what is already posted", a skipped month is caught up
 * by the next run, and running a month twice does nothing. A month is skipped when a later month was already charged.
 */
final class Assets
{
    private const KINDS = ['acquire' => 'assets', 'cost' => 'asset_costs', 'in_service' => 'asset_in_service', 'payment' => 'asset_payments', 'opening' => 'asset_openings', 'dispose' => 'asset_disposals'];
    public const DEPRECIATION = 'asset_depreciation';
    private const CENT = 10000;

    public static function documentKind(string $step): string
    {
        return self::KINDS[$step] ?? throw new LedgerException('bad_document', "unknown asset step $step");
    }

    /** @return list<array{date:string,memo:string,lines:list<array<string,string>>}> */
    public static function entries(Ledger|CompanyBooks $books, string $step, array $d): array
    {
        self::documentKind($step);
        $date = self::date($d['date'] ?? null);
        $id = (string) ($d['id'] ?? '');
        switch ($step) {
            case 'acquire':
                $v = self::amount($d['amount'] ?? $d['cost'] ?? null);
                return $v === 0 ? [] : [self::entry($date, 'Asset in service', [[self::acct($books, $d, 'asset'), $v, true], [self::role($books, 'payable'), $v, false]])];
            case 'cost':
                $v = self::amount($d['amount'] ?? null);
                return $v === 0 ? [] : [self::entry($date, 'Construction cost', [[self::role($books, 'construction_in_progress'), $v, true], [self::role($books, 'payable'), $v, false]])];
            case 'in_service':
                $v = self::amount($d['amount'] ?? null);
                return $v === 0 ? [] : [self::entry($date, 'Put into service', [[self::acct($books, $d, 'asset'), $v, true], [self::role($books, 'construction_in_progress'), $v, false]])];
            case 'payment':
                $v = self::amount($d['amount'] ?? null);
                $from = $d['account'] ?? null;
                if (!is_string($from) || $from === '') {
                    throw new LedgerException('bad_document', 'an asset payment needs the paying account');
                }
                return $v === 0 ? [] : [self::entry($date, 'Asset payment', [[self::role($books, 'payable'), $v, true], [$from, $v, false]])];
            case 'opening':
                $cost = self::amount($d['cost'] ?? null);
                if ($cost === 0) {
                    return [];
                }
                $out = [self::entry($date, 'Opening asset', [[self::acct($books, $d, 'asset'), $cost, true], [self::role($books, 'equity'), $cost, false]])];
                $worn = self::accumulated($d, $date);
                if ($worn > 0) {
                    $out[] = self::entry($date, 'Opening depreciation', [[self::role($books, 'equity'), $worn, true], [self::acct($books, $d, 'accumulated'), $worn, false]]);
                }
                return $out;
            default:
                return self::disposal($books, $d, $date, $id);
        }
    }

    /**
     * Charge the month ('YYYY-MM') for every asset in $assets that is due. Each asset: the fields above, optional stage
     * ('in_progress' is never charged) and disposal_date. Assets that are not in the books, being built, disposed of or
     * with method none are left out. Returns ['charged' => count, 'total' => amount, 'skipped' => count already done].
     *
     * @param list<array<string,mixed>> $assets
     */
    public static function depreciate(Ledger|CompanyBooks $books, array $assets, string $month): array
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', $month, $m) !== 1 || (int) $m[2] < 1 || (int) $m[2] > 12) {
            throw new LedgerException('bad_date', 'a depreciation month is YYYY-MM');
        }
        $end = date('Y-m-t', (int) strtotime("$month-01"));
        $charged = 0;
        $skipped = 0;
        $total = 0;
        foreach ($assets as $a) {
            $id = (string) ($a['id'] ?? '');
            if (($a['stage'] ?? 'in_service') === 'in_progress' || ($a['method'] ?? 'none') === 'none' || !empty($a['disposal_date'])
                || !self::inBooks($books, $id) || self::live($books, 'asset_disposals', $id)) {
                continue;
            }
            if (self::live($books, self::DEPRECIATION, "$id:$month")) {
                $skipped++;
                continue;
            }
            [$before, $later] = self::charged($books, $a, $month);
            $due = self::accumulated($a, $end) - $before;
            if ($later > 0 || $due <= 0) {
                continue;
            }
            $books->documents()->sync(self::DEPRECIATION, "$id:$month", 1, [
                self::entry($end, "Depreciation $month", [[self::acct($books, $a, 'expense'), $due, true], [self::acct($books, $a, 'accumulated'), $due, false]]),
            ]);
            $charged++;
            $total = Money::add($total, $due);
        }
        return ['charged' => $charged, 'total' => Money::format($total), 'skipped' => $skipped];
    }

    /** Accumulated depreciation of an asset to a date, as money text. */
    public static function accumulatedAt(array $asset, string $date): string
    {
        return Money::format(self::accumulated($asset, self::date($date)));
    }

    private static function disposal(Ledger|CompanyBooks $books, array $d, string $date, string $id): array
    {
        if (!self::inBooks($books, $id)) {
            throw new LedgerException('bad_option', 'only an asset that is in the books can be disposed of');
        }
        $cost = self::amount($d['cost'] ?? null);
        $proceeds = self::amount($d['proceeds'] ?? '0');
        $posted = self::postedBefore($books, $d, null);
        $acc = max($posted, self::accumulated($d, $date));
        $catch = $acc - $posted;
        $lines = [[self::acct($books, $d, 'asset'), $cost, false]];
        if ($catch > 0) {
            $lines[] = [self::acct($books, $d, 'expense'), $catch, true];
        }
        if ($acc > 0) {
            $lines[] = [self::acct($books, $d, 'accumulated'), $acc, true];
        }
        if ($proceeds > 0) {
            $to = $d['account'] ?? null;
            $lines[] = [is_string($to) && $to !== '' ? $to : self::role($books, 'cash'), $proceeds, true];
        }
        if ($catch > 0) {
            $lines[] = [self::acct($books, $d, 'accumulated'), $catch, false];
        }
        $result = $proceeds - ($cost - $acc);
        if ($result > 0) {
            $lines[] = [self::role($books, 'asset_gain', 'revenue'), $result, false];
        } elseif ($result < 0) {
            $lines[] = [self::role($books, 'asset_loss', 'expense'), -$result, true];
        }
        return [self::entry($date, 'Asset disposal', $lines)];
    }

    /** Accumulated depreciation already in the books for the asset. */
    private static function postedBefore(Ledger|CompanyBooks $books, array $a, ?string $month): int
    {
        return self::charged($books, $a, $month)[0];
    }

    /**
     * [posted before the month, posted from the month on]: the opening depreciation plus every monthly charge, split at
     * $month (null: everything counts as before).
     *
     * @return array{0:int,1:int}
     */
    private static function charged(Ledger|CompanyBooks $books, array $a, ?string $month): array
    {
        $id = (string) $a['id'];
        $acc = self::acct($books, $a, 'accumulated');
        $net = function (string $kind, string $docId) use ($books, $acc): int {
            $n = 0;
            foreach ($books->sourceTotals($kind, $docId) as $r) {
                if ($r['account'] === $acc) {
                    $n += $r['credit'] - $r['debit'];
                }
            }
            return $n;
        };
        $before = $net('asset_openings', $id);
        $later = 0;
        $start = self::date($a['start'] ?? null);
        $y = (int) substr($start, 0, 4);
        $mo = (int) substr($start, 5, 2);
        $steps = (int) ($a['life_months'] ?? 0) + 2;
        for ($i = 0; $i <= $steps; $i++) {
            $label = sprintf('%04d-%02d', $y + intdiv($mo - 1 + $i, 12), ($mo - 1 + $i) % 12 + 1);
            $v = $net(self::DEPRECIATION, "$id:$label");
            if ($month === null || $label < $month) {
                $before += $v;
            } else {
                $later += $v;
            }
        }
        return [$before, $later];
    }

    private static function accumulated(array $a, string $asOf): int
    {
        $method = $a['method'] ?? 'none';
        if ($method === 'none') {
            return 0;
        }
        if ($method !== 'straight_line') {
            throw new LedgerException('bad_option', "unknown depreciation method $method");
        }
        $life = (int) ($a['life_months'] ?? 0);
        $base = max(0, self::amount($a['cost'] ?? null) - self::amount($a['salvage'] ?? '0'));
        $start = self::date($a['start'] ?? null);
        if ($life <= 0 || $base === 0 || $asOf <= $start) {
            return 0;
        }
        $months = ((int) substr($asOf, 0, 4) - (int) substr($start, 0, 4)) * 12 + (int) substr($asOf, 5, 2) - (int) substr($start, 5, 2)
            - ((int) substr($asOf, 8, 2) < (int) substr($start, 8, 2) ? 1 : 0);
        $months = max(0, min($months, $life));
        if ($months === 0) {
            return 0;
        }
        // base x months / life; the product is never formed. Then rounded half up to the cent.
        $exact = Costing\MovingAverage::mulDiv($base, $months, $life);
        return min($base, intdiv($exact + intdiv(self::CENT, 2), self::CENT) * self::CENT);
    }

    private static function inBooks(Ledger|CompanyBooks $books, string $id): bool
    {
        foreach (['assets', 'asset_in_service', 'asset_openings'] as $kind) {
            if (self::live($books, $kind, $id)) {
                return true;
            }
        }
        return false;
    }

    private static function live(Ledger|CompanyBooks $books, string $kind, string $id): bool
    {
        foreach ($books->documentEntries($kind, $id) as $e) {
            if (!$e['reversed']) {
                return true;
            }
        }
        return false;
    }

    private static function acct(Ledger|CompanyBooks $books, array $a, string $slot): string
    {
        $given = $a['accounts'][$slot] ?? null;
        if (is_string($given) && $given !== '') {
            return $given;
        }
        return self::role($books, ['asset' => 'fixed_asset', 'accumulated' => 'accumulated_depreciation', 'expense' => 'depreciation_expense'][$slot]);
    }

    private static function role(Ledger|CompanyBooks $books, string ...$roles): string
    {
        foreach ($roles as $r) {
            $a = $books->accountByRole($r);
            if ($a !== null) {
                return $a['id'];
            }
        }
        throw new LedgerException('role_missing', 'no account has the role ' . $roles[0]);
    }

    private static function entry(string $date, string $memo, array $lines): array
    {
        return ['date' => $date, 'memo' => $memo, 'lines' => array_map(fn ($l) => ['account' => $l[0], 'debit' => $l[2] ? Money::format($l[1]) : '0', 'credit' => $l[2] ? '0' : Money::format($l[1])], $lines)];
    }

    private static function amount(mixed $v): int
    {
        if ($v === null) {
            throw new LedgerException('bad_amount', 'an asset document needs an amount');
        }
        $n = Money::parse($v);
        if ($n < 0) {
            throw new LedgerException('bad_amount', 'an amount cannot be negative');
        }
        return $n;
    }

    private static function date(mixed $d): string
    {
        if (!is_string($d) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) !== 1) {
            throw new LedgerException('bad_date', 'a date is YYYY-MM-DD');
        }
        return $d;
    }
}
