<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use PDO;

/**
 * Ledger health, part 1: structural checks. Read only: it looks, it never changes a book.
 *
 * Example: a sale was deleted in the host application, but its entry was never reversed. Every report still counts the
 * sale. No error is raised, the numbers are simply wrong. The health run finds it: "sales:42 left 100.00 behind",
 * with the fix kind "reverse".
 *
 * What it looks for (posted entries of the bound company only; drafts never count):
 *  - unbalanced:      an entry whose debits and credits differ.            fix: review
 *  - missing_account: a line on an account that does not exist, or that belongs to another company.   fix: reclassify
 *  - header_posting:  a header account (one with sub-accounts, or not a posting account) whose lines do not net to zero.  fix: reclassify
 *  - type_mismatch:   a sub-account whose type differs from its parent's.   fix: review
 *  - orphan_posting:  entries of a document that no longer exists still count (net of its reversals is not zero).
 *                     Needs the list of documents that do exist: option documents = [kind => [ids]]. Only kinds
 *                     named there are checked.                              fix: reverse
 *  - wrong_side:      inventory with a credit balance, receivable with a credit balance (the customer is owed money).
 *                                                                           fix: review
 *
 * Part 2 (each is switched on by an option, because it needs facts only the caller has):
 *  - inventory_source: option inventory = true. The inventory accounts (role inventory), by source of the entry. A source that
 *                     should not touch inventory (an expense, a payment, a hand-made entry ...) and whose net there is not zero
 *                     is a finding: subject = the source kind or "manual"; details lines, debit, credit, net and suggested (the
 *                     role the amount probably belongs to). Normal sources: INVENTORY_SOURCES.   fix: reclassify
 *  - inventory_gap:   option stock_value = "123.45" (stock on hand at cost, counted by the caller). Reports the difference when
 *                     the inventory in the books is not equal to it: details ledger, stock, difference.   fix: review
 *  - sale_cost_short: option sale_costs = [{id, posted, after}]: completed sales with the cost they were posted at and the cost
 *                     they would get now. Listed when posted is less than after (a sale posted at zero cost is the usual
 *                     case). Skipped while the cost method is off.                      fix: recalculate
 *  - missing_posting: option should_have = [{kind, id, amount}]: documents that should have an entry. Listed when no live
 *                     entry (not reversed) of that kind and id exists. A zero amount posts nothing and is skipped. details:
 *                     cause (auto_journal_off when automation is off, else posting_failed), severity error for a failed
 *                     posting, warning when automation is off.   fix: repost (sales, purchases, expenses), else resave
 * Fix kinds: reclassify (move the lines to the right account), reverse (reverse what a deleted document left),
 * recalculate (repost a computed amount; used by later checks), review (a person decides).
 *
 * A clean ledger has no findings. Use Ledger::health() (or $ledger->company($id)->health()) to run it.
 */
final class Health
{
    public const FIXES = ['reclassify', 'reverse', 'recalculate', 'review', 'repost', 'resave'];

    /** Sources that rightly move inventory. */
    public const INVENTORY_SOURCES = ['purchases', 'purchase_returns', 'sales', 'sale_returns', 'openings', 'reclass', 'inventory_true_up'];

    /** Where an entry of each source probably belongs when it landed on inventory by mistake: a posting role. */
    public const INVENTORY_SUGGESTIONS = [
        'expenses' => 'expense', 'deposits' => 'owner_capital', 'payments' => 'receivable', 'sale_return_payments' => 'receivable',
        'purchase_payments' => 'payable', 'purchase_return_payments' => 'payable', 'transfers' => 'cash',
        'assets' => 'fixed_asset', 'asset_in_service' => 'fixed_asset', 'asset_costs' => 'construction_in_progress',
        'asset_depreciation' => 'accumulated_depreciation',
    ];

    /** Documents that can be posted again by the host from the document itself. */
    public const REPOSTABLE = ['sales', 'purchases', 'expenses'];

    /**
     * @param array{documents?:array<string,array<int,string|int>>,inventory?:bool,stock_value?:string,sale_costs?:list<array<string,string>>,should_have?:list<array<string,string>>} $options
     * @return array{ok:bool,findings:list<array<string,mixed>>}
     */
    public static function scan(PDO $db, string $company, array $options = []): array
    {
        $findings = [];
        foreach ([self::unbalanced($db, $company), self::missingAccounts($db, $company), self::headerPostings($db, $company),
            self::typeMismatches($db, $company), self::orphans($db, $company, $options['documents'] ?? null), self::wrongSide($db, $company)] as $part) {
            array_push($findings, ...$part);
        }
        $stock = isset($options['stock_value']) ? Money::parse((string) $options['stock_value']) : null;
        if (($options['inventory'] ?? false) === true || $stock !== null) {
            array_push($findings, ...self::inventorySources($db, $company, ($options['inventory'] ?? false) === true));
            if ($stock !== null) {
                array_push($findings, ...self::inventoryGap($db, $company, $stock));
            }
        }
        if (isset($options['sale_costs'])) {
            array_push($findings, ...self::saleCosts($db, $company, $options['sale_costs']));
        }
        if (isset($options['should_have'])) {
            array_push($findings, ...self::missingPostings($db, $company, $options['should_have']));
        }
        return ['ok' => $findings === [], 'findings' => $findings];
    }

    private static function finding(string $check, string $severity, string $fix, string $subject, array $more = []): array
    {
        return ['check' => $check, 'severity' => $severity, 'fix' => $fix, 'subject' => $subject] + $more;
    }

    /** @return array<int,array<string,mixed>> */
    private static function rows(PDO $db, string $sql, array $args): array
    {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function unbalanced(PDO $db, string $company): array
    {
        $out = [];
        foreach (self::rows($db, "SELECT j.id, SUM(l.debit) AS d, SUM(l.credit) AS c FROM journals j JOIN lines l ON l.journal_id = j.id
            WHERE j.company_id = ? AND j.status = 'posted' GROUP BY j.id HAVING SUM(l.debit) <> SUM(l.credit) ORDER BY j.seq", [$company]) as $r) {
            $out[] = self::finding('unbalanced', 'error', 'review', $r['id'], ['debit' => Money::format((int) $r['d']), 'credit' => Money::format((int) $r['c'])]);
        }
        return $out;
    }

    private static function missingAccounts(PDO $db, string $company): array
    {
        $out = [];
        foreach (self::rows($db, "SELECT j.id, l.n, l.account FROM journals j JOIN lines l ON l.journal_id = j.id LEFT JOIN accounts a ON a.id = l.account
            WHERE j.company_id = ? AND j.status = 'posted' AND (a.id IS NULL OR a.company_id <> j.company_id) ORDER BY j.seq, l.n", [$company]) as $r) {
            $out[] = self::finding('missing_account', 'error', 'reclassify', $r['id'], ['line' => (int) $r['n'], 'account' => $r['account']]);
        }
        return $out;
    }

    private static function headerPostings(PDO $db, string $company): array
    {
        $out = [];
        foreach (self::rows($db, "SELECT a.id, a.code, COUNT(*) AS n, SUM(l.debit) AS d, SUM(l.credit) AS c FROM lines l JOIN journals j ON j.id = l.journal_id JOIN accounts a ON a.id = l.account
            WHERE j.company_id = ? AND a.company_id = ? AND j.status = 'posted'
              AND (a.posting = 0 OR EXISTS (SELECT 1 FROM accounts k WHERE k.parent = a.id))
            GROUP BY a.id HAVING SUM(l.debit) <> SUM(l.credit) ORDER BY a.code", [$company, $company]) as $r) {
            $out[] = self::finding('header_posting', 'warning', 'reclassify', $r['id'], ['code' => $r['code'], 'lines' => (int) $r['n'], 'balance' => Money::format((int) $r['d'] - (int) $r['c'])]);
        }
        return $out;
    }

    private static function typeMismatches(PDO $db, string $company): array
    {
        $out = [];
        foreach (self::rows($db, 'SELECT c.id, c.code, c.type, p.id AS parent, p.type AS parent_type FROM accounts c JOIN accounts p ON p.id = c.parent
            WHERE c.company_id = ? AND c.type <> p.type ORDER BY c.code', [$company]) as $r) {
            $out[] = self::finding('type_mismatch', 'warning', 'review', $r['id'], ['code' => $r['code'], 'type' => $r['type'], 'parent' => $r['parent'], 'parent_type' => $r['parent_type']]);
        }
        return $out;
    }

    /** @param array<string,array<int,string|int>>|null $documents */
    private static function orphans(PDO $db, string $company, ?array $documents): array
    {
        if ($documents === null) {
            return [];
        }
        $net = [];
        foreach (self::rows($db, "SELECT j.source_kind AS k, j.source_id AS i, l.account, SUM(l.debit) - SUM(l.credit) AS net FROM journals j JOIN lines l ON l.journal_id = j.id
            WHERE j.company_id = ? AND j.status = 'posted' AND j.source_kind IS NOT NULL AND j.source_kind <> 'year_close' GROUP BY j.source_kind, j.source_id, l.account", [$company]) as $r) {
            if (!array_key_exists($r['k'], $documents) || in_array($r['i'], array_map('strval', $documents[$r['k']]), true)) {
                continue;
            }
            if ((int) $r['net'] !== 0) {
                $net[$r['k'] . ':' . $r['i']] = Money::add($net[$r['k'] . ':' . $r['i']] ?? 0, max(0, (int) $r['net']));
            }
        }
        ksort($net);
        $out = [];
        foreach ($net as $subject => $amount) {
            $out[] = self::finding('orphan_posting', 'error', 'reverse', $subject, ['left_behind' => Money::format($amount)]);
        }
        return $out;
    }

    private static function wrongSide(PDO $db, string $company): array
    {
        $out = [];
        foreach (self::rows($db, "SELECT a.id, a.code, a.role, SUM(l.debit) - SUM(l.credit) AS net FROM lines l JOIN journals j ON j.id = l.journal_id JOIN accounts a ON a.id = l.account
            WHERE j.company_id = ? AND a.company_id = ? AND j.status = 'posted' AND a.role IN ('inventory', 'receivable') GROUP BY a.id HAVING SUM(l.debit) < SUM(l.credit) ORDER BY a.code", [$company, $company]) as $r) {
            $out[] = self::finding('wrong_side', 'warning', 'review', $r['id'], ['code' => $r['code'], 'role' => $r['role'], 'balance' => Money::format((int) $r['net'])]);
        }
        return $out;
    }

    /** Net of the inventory accounts, by source. @return array<string,array{lines:int,debit:int,credit:int}> */
    private static function inventoryBySource(PDO $db, string $company): array
    {
        $by = [];
        foreach (self::rows($db, "SELECT CASE WHEN j.source_kind = 'reclass' THEN COALESCE(o.source_kind, 'manual') ELSE COALESCE(j.source_kind, 'manual') END AS k, COUNT(*) AS n, SUM(l.debit) AS d, SUM(l.credit) AS c FROM lines l JOIN journals j ON j.id = l.journal_id
            LEFT JOIN journals o ON j.source_kind = 'reclass' AND o.id = j.source_id
            JOIN accounts a ON a.id = l.account WHERE j.company_id = ? AND a.company_id = ? AND j.status = 'posted' AND a.role = 'inventory' GROUP BY k ORDER BY k", [$company, $company]) as $r) {
            $by[$r['k']] = ['lines' => (int) $r['n'], 'debit' => (int) $r['d'], 'credit' => (int) $r['c']];
        }
        return $by;
    }

    private static function inventorySources(PDO $db, string $company, bool $report): array
    {
        $out = [];
        if (!$report) {
            return $out;
        }
        foreach (self::inventoryBySource($db, $company) as $source => $v) {
            $net = $v['debit'] - $v['credit'];
            if (in_array($source, self::INVENTORY_SOURCES, true) || $net === 0) {
                continue;
            }
            $out[] = self::finding('inventory_source', 'warning', 'reclassify', $source, [
                'lines' => $v['lines'], 'debit' => Money::format($v['debit']), 'credit' => Money::format($v['credit']), 'net' => Money::format($net),
                'suggested' => self::INVENTORY_SUGGESTIONS[$source] ?? null,
            ]);
        }
        return $out;
    }

    private static function inventoryGap(PDO $db, string $company, int $stock): array
    {
        $acc = self::rows($db, "SELECT id FROM accounts WHERE company_id = ? AND role = 'inventory' ORDER BY code", [$company]);
        if ($acc === []) {
            return [];
        }
        $ledger = 0;
        foreach (self::inventoryBySource($db, $company) as $v) {
            $ledger += $v['debit'] - $v['credit'];
        }
        if ($ledger === $stock) {
            return [];
        }
        return [self::finding('inventory_gap', 'warning', 'review', $acc[0]['id'], [
            'ledger' => Money::format($ledger), 'stock' => Money::format($stock), 'difference' => Money::format($ledger - $stock),
        ])];
    }

    /** @param list<array<string,string>> $sales */
    private static function saleCosts(PDO $db, string $company, array $sales): array
    {
        if ((new Costing\CostMethod($db, $company))->current() === 'off') {
            return [];
        }
        $out = [];
        foreach ($sales as $s) {
            $posted = Money::parse((string) $s['posted']);
            $after = Money::parse((string) $s['after']);
            if ($posted < $after) {
                $out[] = self::finding('sale_cost_short', 'warning', 'recalculate', (string) $s['id'], ['posted' => Money::format($posted), 'after' => Money::format($after)]);
            }
        }
        return $out;
    }

    /** @param list<array<string,string>> $documents */
    private static function missingPostings(PDO $db, string $company, array $documents): array
    {
        $st = $db->prepare('SELECT value FROM settings WHERE company_id = ? AND name = ?');
        $st->execute([$company, 'automation']);
        $off = $st->fetchColumn() === 'off';
        $out = [];
        foreach ($documents as $d) {
            if (Money::parse((string) ($d['amount'] ?? '0')) <= 0) {
                continue;
            }
            $live = self::rows($db, "SELECT 1 FROM journals j WHERE j.company_id = ? AND j.source_kind = ? AND j.source_id = ? AND j.reverses IS NULL AND j.status IN ('posted', 'draft')
                AND NOT EXISTS (SELECT 1 FROM journals r WHERE r.reverses = j.id AND r.status = 'posted') LIMIT 1", [$company, $d['kind'], (string) $d['id']]);
            if ($live !== []) {
                continue;
            }
            $out[] = self::finding('missing_posting', $off ? 'warning' : 'error', in_array($d['kind'], self::REPOSTABLE, true) ? 'repost' : 'resave', $d['kind'] . ':' . $d['id'], [
                'cause' => $off ? 'auto_journal_off' : 'posting_failed', 'amount' => Money::format(Money::parse((string) $d['amount'])),
            ]);
        }
        return $out;
    }
}
