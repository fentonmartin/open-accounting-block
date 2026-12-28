<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use PDO;

/**
 * The consolidated trial balance: a report over several companies, grouped by the group chart of a scheme.
 *
 * It reads posted entries only and never writes to any company's books. Every combined figure has one column per
 * company and a total, and can be drilled down to company, account and entry ids. Balances are debit minus credit.
 * In this version all chosen companies must keep their books in the same currency; translation is a later layer.
 */
final class Consolidation
{
    public function __construct(private PDO $db, private ChartMaps $maps)
    {
    }

    /**
     * Options: companies (required), scheme ('group'), as_of (date), unmapped ('refuse' | 'include' | 'only'),
     * types (list of account types), branch (group code prefix), drill (bool).
     *
     * @return array{scheme:string,as_of:?string,companies:string[],currency:?string,rows:array,unmapped:?array}
     */
    public function trialBalance(array $o): array
    {
        $companies = array_values(array_unique($o['companies'] ?? []));
        if ($companies === []) {
            throw new LedgerException('bad_company', 'consolidation needs at least one company');
        }
        $scheme = $o['scheme'] ?? 'group';
        $mode = $o['unmapped'] ?? 'refuse';
        if (!in_array($mode, ['refuse', 'include', 'only'], true)) {
            throw new LedgerException('bad_option', "unmapped must be refuse, include or only, not $mode");
        }
        $types = $o['types'] ?? null;
        $branch = $o['branch'] ?? null;
        $drill = (bool) ($o['drill'] ?? false);
        $asOf = $o['as_of'] ?? null;
        if ($asOf !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf) !== 1) {
            throw new LedgerException('bad_date', 'as_of must be YYYY-MM-DD');
        }
        $currency = null;
        $currencies = [];
        foreach ($companies as $c) {
            $st = $this->db->prepare('SELECT currency FROM companies WHERE id = ?');
            $st->execute([$c]);
            $cur = $st->fetchColumn();
            if ($cur === false) {
                throw new LedgerException('unknown_company', "unknown company $c");
            }
            if ($cur !== null && $cur !== '') {
                $currencies[$cur] = true;
            }
        }
        if (count($currencies) > 1) {
            throw new LedgerException('currency_mismatch', 'the companies keep books in ' . implode(', ', array_keys($currencies)) . '; translation is needed first');
        }
        $currency = $currencies === [] ? null : (string) array_key_first($currencies);

        $groups = [];
        foreach ($this->maps->groupAccounts() as $g) {
            $groups[$g['code']] = $g;
        }
        $lines = $this->lines($scheme, $companies, $asOf);
        $cells = [];   // key => company => net
        $detail = [];  // key => list
        $keys = [];
        $unmappedTotal = 0;
        foreach ($lines as $l) {
            if ($types !== null && !in_array($l['type'], $types, true)) {
                continue;
            }
            $key = $l['group'];
            if ($key === null) {
                $unmappedTotal = Money::add($unmappedTotal, $l['net']);
                $key = '';
            } elseif ($branch !== null && !str_starts_with($key, $branch)) {
                continue;
            }
            $cells[$key][$l['company']] = Money::add($cells[$key][$l['company']] ?? 0, $l['net']);
            $detail[$key][$l['company'] . "\0" . $l['account']] ??= ['company' => $l['company'], 'account' => $l['account'], 'code' => $l['code'], 'name' => $l['name'], 'net' => 0, 'entries' => []];
            $d = &$detail[$key][$l['company'] . "\0" . $l['account']];
            $d['net'] = Money::add($d['net'], $l['net']);
            $d['entries'][$l['journal']] = true;
            unset($d);
            $keys[$key] = true;
        }
        $hasUnmapped = false;
        foreach ($detail[''] ?? [] as $d) {
            $hasUnmapped = $hasUnmapped || $d['net'] !== 0;
        }
        if ($mode === 'refuse' && $hasUnmapped) {
            throw new LedgerException('unmapped_balances', 'some accounts with a balance have no mapping in scheme ' . $scheme . '; map them or ask for the unmapped line');
        }

        $build = function (string $key) use ($cells, $detail, $companies, $drill): array {
            $columns = [];
            $total = 0;
            foreach ($companies as $c) {
                $n = $cells[$key][$c] ?? 0;
                $columns[$c] = Money::format($n);
                $total = Money::add($total, $n);
            }
            $row = ['columns' => $columns, 'total' => Money::format($total)];
            if ($drill) {
                $rows = [];
                foreach ($detail[$key] ?? [] as $d) {
                    $ids = array_map('strval', array_keys($d['entries']));
                    sort($ids);
                    $rows[] = ['company' => $d['company'], 'account' => $d['account'], 'code' => $d['code'], 'name' => $d['name'], 'balance' => Money::format($d['net']), 'entries' => $ids];
                }
                $row['drill'] = $rows;
            }
            return $row;
        };

        $rows = [];
        if ($mode !== 'only') {
            $codes = array_map('strval', array_filter(array_keys($keys), fn ($k) => (string) $k !== ''));
            sort($codes, SORT_STRING);
            foreach ($codes as $code) {
                $rows[] = ['code' => $code, 'name' => $groups[$code]['name'], 'type' => $groups[$code]['type']] + $build($code);
            }
        }
        $unmapped = null;
        if ($mode !== 'refuse' && isset($keys[''])) {
            $unmapped = ['flagged' => true] + $build('');
        }
        return ['scheme' => $scheme, 'as_of' => $asOf, 'companies' => $companies, 'currency' => $currency, 'rows' => $rows, 'unmapped' => $unmapped];
    }

    /** One row per company account and entry: the net (debit minus credit) of that entry on that account. */
    private function lines(string $scheme, array $companies, ?string $asOf): array
    {
        $in = implode(',', array_fill(0, count($companies), '?'));
        $sql = "SELECT a.company_id AS company, a.id AS account, a.code, a.name, a.type, m.group_code AS grp, j.id AS journal,
                       COALESCE(SUM(l.debit), 0) AS d, COALESCE(SUM(l.credit), 0) AS c
                FROM accounts a
                JOIN lines l ON l.account = a.id
                JOIN journals j ON j.id = l.journal_id AND j.status = 'posted'" . ($asOf !== null ? ' AND j.date <= ?' : '') . "
                LEFT JOIN chart_maps m ON m.account_id = a.id AND m.scheme = ?
                WHERE a.company_id IN ($in)
                GROUP BY a.id, j.id ORDER BY a.company_id, a.code, j.seq";
        $args = $asOf !== null ? [$asOf] : [];
        $args[] = $scheme;
        $st = $this->db->prepare($sql);
        $st->execute(array_merge($args, $companies));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['company' => $r['company'], 'account' => $r['account'], 'code' => $r['code'], 'name' => $r['name'], 'type' => $r['type'],
                'group' => $r['grp'], 'journal' => $r['journal'], 'net' => (int) $r['d'] - (int) $r['c']];
        }
        return $out;
    }
}
