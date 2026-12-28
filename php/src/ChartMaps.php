<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use PDO;

/**
 * The group chart and the mapping of company accounts onto it.
 *
 * Group accounts belong to the installation, not to a company. A mapping says "this company account is this group
 * account" inside a named scheme (for example 'group' or a tax-filing scheme). Many company accounts may map to one
 * group account; one company account maps to at most one group account per scheme, and only to one of the same type.
 * Remapping changes how reports group balances. It never touches an entry.
 */
final class ChartMaps
{
    public function __construct(private PDO $db)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS group_accounts (code TEXT PRIMARY KEY, name TEXT NOT NULL, type TEXT NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS chart_maps (scheme TEXT NOT NULL, account_id TEXT NOT NULL REFERENCES accounts(id), group_code TEXT NOT NULL REFERENCES group_accounts(code), PRIMARY KEY (scheme, account_id))');
    }

    /** @param array{code:string,name:string,type:string} $g */
    public function addGroupAccount(array $g): string
    {
        foreach (['code', 'name', 'type'] as $k) {
            if (!isset($g[$k]) || !is_string($g[$k]) || $g[$k] === '') {
                throw new LedgerException('bad_group_account', "a group account needs a $k");
            }
        }
        if (!in_array($g['type'], Ledger::TYPES, true)) {
            throw new LedgerException('bad_group_account', 'unknown account type ' . $g['type']);
        }
        if ($this->group($g['code']) !== null) {
            throw new LedgerException('duplicate_account', 'group account ' . $g['code'] . ' already exists');
        }
        $this->db->prepare('INSERT INTO group_accounts (code, name, type) VALUES (?, ?, ?)')->execute([$g['code'], $g['name'], $g['type']]);
        return $g['code'];
    }

    /** @return array<int,array{code:string,name:string,type:string}> */
    public function groupAccounts(): array
    {
        return $this->db->query('SELECT code, name, type FROM group_accounts ORDER BY code')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int,array{scheme:string,company:string,account:string,group:string}> */
    public function all(): array
    {
        return array_map(
            fn ($r) => ['scheme' => $r['scheme'], 'company' => $r['company_id'], 'account' => $r['account_id'], 'group' => $r['group_code']],
            $this->db->query('SELECT m.scheme, a.company_id, m.account_id, m.group_code FROM chart_maps m JOIN accounts a ON a.id = m.account_id ORDER BY m.scheme, a.company_id, m.account_id')->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** Map (or remap) one company account to a group account in a scheme. */
    public function map(string $scheme, string $company, string $accountId, string $groupCode): void
    {
        self::checkScheme($scheme);
        if (!Companies::exists($this->db, $company)) {
            throw new LedgerException('unknown_company', "unknown company $company");
        }
        $st = $this->db->prepare('SELECT type FROM accounts WHERE id = ? AND company_id = ?');
        $st->execute([$accountId, $company]);
        $type = $st->fetchColumn();
        if ($type === false) {
            throw new LedgerException('unknown_account', "unknown account $accountId in company $company");
        }
        $g = $this->group($groupCode) ?? throw new LedgerException('unknown_group_account', "unknown group account $groupCode");
        if ($g['type'] !== $type) {
            throw new LedgerException('map_type_mismatch', "a $type account cannot map to the " . $g['type'] . " account $groupCode");
        }
        $this->db->prepare('INSERT INTO chart_maps (scheme, account_id, group_code) VALUES (?, ?, ?) ON CONFLICT (scheme, account_id) DO UPDATE SET group_code = excluded.group_code')
            ->execute([$scheme, $accountId, $groupCode]);
    }

    /**
     * Accounts of the chosen companies that carry a balance (posted entries) and have no mapping in the scheme.
     *
     * @param string[] $companies
     * @return array<int,array{company:string,account:string,code:string,name:string,type:string,balance:string}>
     */
    public function unmapped(string $scheme, array $companies): array
    {
        self::checkScheme($scheme);
        $out = [];
        foreach ($this->balances($scheme, $companies, null) as $r) {
            if ($r['group'] === null && $r['net'] !== 0) {
                $out[] = ['company' => $r['company'], 'account' => $r['account'], 'code' => $r['code'], 'name' => $r['name'], 'type' => $r['type'], 'balance' => $r['balance']];
            }
        }
        return $out;
    }

    /**
     * Posted balances (debit minus credit) of the chosen companies grouped by group account in a scheme, plus the net of
     * everything unmapped. Per-company detail is in unmapped(); full consolidation is a later layer.
     *
     * @param string[] $companies
     */
    public function groupBalances(string $scheme, array $companies, ?string $asOf): array
    {
        self::checkScheme($scheme);
        $sum = [];
        $un = 0;
        foreach ($this->balances($scheme, $companies, $asOf) as $r) {
            if ($r['group'] === null) {
                $un = Money::add($un, $r['net']);
            } else {
                $sum[$r['group']] = Money::add($sum[$r['group']] ?? 0, $r['net']);
            }
        }
        ksort($sum);
        $names = [];
        foreach ($this->groupAccounts() as $g) {
            $names[$g['code']] = $g;
        }
        $rows = [];
        foreach ($sum as $code => $net) {
            $rows[] = ['code' => $code, 'name' => $names[$code]['name'], 'type' => $names[$code]['type'], 'balance' => Money::format($net)];
        }
        return ['rows' => $rows, 'unmapped' => Money::format($un)];
    }

    /** @param string[] $companies */
    private function balances(string $scheme, array $companies, ?string $asOf): array
    {
        foreach ($companies as $c) {
            if (!Companies::exists($this->db, $c)) {
                throw new LedgerException('unknown_company', "unknown company $c");
            }
        }
        if ($companies === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($companies), '?'));
        $sql = "SELECT a.company_id AS company, a.id AS account, a.code, a.name, a.type, m.group_code AS grp,
                       COALESCE(SUM(l.debit), 0) AS d, COALESCE(SUM(l.credit), 0) AS c
                FROM accounts a
                JOIN lines l ON l.account = a.id
                JOIN journals j ON j.id = l.journal_id AND j.status = 'posted'" . ($asOf !== null ? ' AND j.date <= ?' : '') . "
                LEFT JOIN chart_maps m ON m.account_id = a.id AND m.scheme = ?
                WHERE a.company_id IN ($in)
                GROUP BY a.id ORDER BY a.company_id, a.code";
        $args = $asOf !== null ? [$asOf] : [];
        $args[] = $scheme;
        $st = $this->db->prepare($sql);
        $st->execute(array_merge($args, array_values($companies)));
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $net = (int) $r['d'] - (int) $r['c'];
            $rows[] = ['company' => $r['company'], 'account' => $r['account'], 'code' => $r['code'], 'name' => $r['name'], 'type' => $r['type'],
                'group' => $r['grp'], 'net' => $net, 'balance' => Money::format($net)];
        }
        return $rows;
    }

    private function group(string $code): ?array
    {
        $st = $this->db->prepare('SELECT code, name, type FROM group_accounts WHERE code = ?');
        $st->execute([$code]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    private static function checkScheme(string $scheme): void
    {
        if (preg_match('/^[a-z0-9_-]{1,32}$/', $scheme) !== 1) {
            throw new LedgerException('bad_scheme', 'a scheme name is lower-case letters, digits, dash or underscore');
        }
    }
}
