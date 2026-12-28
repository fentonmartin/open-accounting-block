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
 *  - header_posting:  a line on a header account (one with sub-accounts, or not a posting account).    fix: reclassify
 *  - type_mismatch:   a sub-account whose type differs from its parent's.   fix: review
 *  - orphan_posting:  entries of a document that no longer exists still count (net of its reversals is not zero).
 *                     Needs the list of documents that do exist: option documents = [kind => [ids]]. Only kinds
 *                     named there are checked.                              fix: reverse
 *  - wrong_side:      inventory with a credit balance, receivable with a credit balance (the customer is owed money).
 *                                                                           fix: review
 * Fix kinds: reclassify (move the lines to the right account), reverse (reverse what a deleted document left),
 * recalculate (repost a computed amount; used by later checks), review (a person decides).
 *
 * A clean ledger has no findings. Use Ledger::health() (or $ledger->company($id)->health()) to run it.
 */
final class Health
{
    public const FIXES = ['reclassify', 'reverse', 'recalculate', 'review'];

    /**
     * @param array{documents?:array<string,array<int,string|int>>} $options
     * @return array{ok:bool,findings:list<array<string,mixed>>}
     */
    public static function scan(PDO $db, string $company, array $options = []): array
    {
        $findings = [];
        foreach ([self::unbalanced($db, $company), self::missingAccounts($db, $company), self::headerPostings($db, $company),
            self::typeMismatches($db, $company), self::orphans($db, $company, $options['documents'] ?? null), self::wrongSide($db, $company)] as $part) {
            array_push($findings, ...$part);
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
            GROUP BY a.id ORDER BY a.code", [$company, $company]) as $r) {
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
}
