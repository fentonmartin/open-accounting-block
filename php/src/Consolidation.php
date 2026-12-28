<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use PDO;

/**
 * The consolidated trial balance: a report over several companies, grouped by the group chart of a scheme.
 *
 * It reads posted entries only and never writes to any company's books. Every combined figure has one column per
 * company and a total, and can be drilled down to company, account and entry ids. Balances are debit minus credit.
 * Companies must keep their books in one currency, unless group_currency is given. Then each company in another
 * currency is translated first: assets and liabilities at the closing rate, income and expense at the average rate,
 * equity at the historical rate, all for the as_of date. The net of each account is translated once and rounded half
 * away from zero. Because the three rates differ, the translated books of a company do not balance by themselves; the
 * difference is shown as its own equity row (code CTA, or translation_account) so the combined total is still zero.
 * No rate: refused with rate_missing. Intercompany links are matched in each company's own currency.
 *
 * Intercompany: entries carry an optional link id. A link whose receivable (role ic_receivable) and payable (role
 * ic_payable) sides cancel is matched. With eliminate_intercompany the lines of matched links on those two roles are
 * left out, and so are the income and expense lines of the link when they cancel each other across companies. Links
 * that are one-sided or disagree are never eliminated; intercompanyCheck lists them.
 */
final class Consolidation
{
    private const IC_ROLES = ['ic_receivable', 'ic_payable'];

    public function __construct(private PDO $db, private ChartMaps $maps, private Rates $rates)
    {
    }

    /**
     * Options: companies (required), scheme ('group'), as_of (date), unmapped ('refuse' | 'include' | 'only'),
     * types (list of account types), branch (group code prefix), drill (bool), eliminate_intercompany (bool, default false),
     * group_currency (three-letter code), translation_account (group code of the difference row, default CTA),
     * from (period start: only entries on or after it), without_close (bool: leave year-close entries out).
     *
     * @return array{scheme:string,as_of:?string,companies:string[],currency:?string,rows:array,unmapped:?array,intercompany:array}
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
        $groupCur = $o['group_currency'] ?? null;
        if ($groupCur !== null && (!is_string($groupCur) || preg_match('/^[A-Z]{3}$/', $groupCur) !== 1)) {
            throw new LedgerException('bad_option', 'group_currency is a three-letter code such as IDR');
        }
        $ctaCode = $o['translation_account'] ?? 'CTA';
        $currency = null;
        $currencies = [];
        $own = [];
        foreach ($companies as $c) {
            $st = $this->db->prepare('SELECT currency FROM companies WHERE id = ?');
            $st->execute([$c]);
            $cur = $st->fetchColumn();
            if ($cur === false) {
                throw new LedgerException('unknown_company', "unknown company $c");
            }
            if ($cur !== null && $cur !== '') {
                $currencies[$cur] = true;
                $own[$c] = $cur;
            }
        }
        if ($groupCur === null && count($currencies) > 1) {
            throw new LedgerException('currency_mismatch', 'the companies keep books in ' . implode(', ', array_keys($currencies)) . '; translation is needed first');
        }
        $currency = $groupCur ?? ($currencies === [] ? null : (string) array_key_first($currencies));
        $foreign = [];
        foreach ($own as $c => $cur) {
            if ($groupCur !== null && $cur !== $groupCur) {
                $foreign[$c] = $cur;
            }
        }
        if ($foreign !== [] && $asOf === null) {
            throw new LedgerException('bad_date', 'translation needs as_of: rates belong to a date');
        }

        $groups = [];
        foreach ($this->maps->groupAccounts() as $g) {
            $groups[$g['code']] = $g;
        }
        $from = $o['from'] ?? null;
        if ($from !== null && (!is_string($from) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1)) {
            throw new LedgerException('bad_date', 'from must be YYYY-MM-DD');
        }
        $lines = $this->lines($scheme, $companies, $asOf, $from, !($o['without_close'] ?? false));
        $eliminate = (bool) ($o['eliminate_intercompany'] ?? false);
        $skip = $eliminate ? $this->eliminations($lines) : [];
        $intercompany = $this->problems($lines);
        $allNet = [];  // company, account => type and net before any filter, for the translation difference
        $cells = [];   // key => company => net
        $detail = [];  // key => list
        $keys = [];
        $unmappedTotal = 0;
        foreach ($lines as $l) {
            if (isset($skip[$l['link'] . "\0" . $l['account']])) {
                continue;
            }
            $ak = $l['company'] . "\0" . $l['account'];
            $allNet[$ak] ??= ['company' => $l['company'], 'type' => $l['type'], 'net' => 0];
            $allNet[$ak]['net'] = Money::add($allNet[$ak]['net'], $l['net']);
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
            $detail[$key][$l['company'] . "\0" . $l['account']] ??= ['company' => $l['company'], 'account' => $l['account'], 'code' => $l['code'], 'name' => $l['name'], 'type' => $l['type'], 'net' => 0, 'entries' => []];
            $d = &$detail[$key][$l['company'] . "\0" . $l['account']];
            $d['net'] = Money::add($d['net'], $l['net']);
            $d['entries'][$l['journal']] = true;
            unset($d);
            $keys[$key] = true;
        }
        if ($foreign !== []) {
            $translate = function (string $company, string $type, int $net) use ($foreign, $groupCur, $asOf): int {
                if (!isset($foreign[$company]) || $net === 0) {
                    return $net;
                }
                return Rates::convert($net, $this->rates->lookup($foreign[$company], (string) $groupCur, Rates::kindFor($type), (string) $asOf));
            };
            $cells = [];
            foreach ($detail as $key => &$accounts) {
                foreach ($accounts as &$d) {
                    $d['net'] = $translate($d['company'], $d['type'], $d['net']);
                    $cells[$key][$d['company']] = Money::add($cells[$key][$d['company']] ?? 0, $d['net']);
                }
                unset($d);
            }
            unset($accounts);
            $diff = [];
            foreach ($allNet as $a) {
                $diff[$a['company']] = Money::add($diff[$a['company']] ?? 0, $translate($a['company'], $a['type'], $a['net']));
            }
            $show = $mode !== 'only' && $branch === null && ($types === null || in_array('equity', $types, true));
            foreach ($diff as $c => $n) {
                if ($n !== 0 && isset($foreign[$c]) && $show) {
                    $cells[$ctaCode][$c] = -$n;
                    $detail[$ctaCode][$c . "\0"] = ['company' => $c, 'account' => '', 'code' => '', 'name' => 'Translation difference', 'type' => 'equity', 'net' => -$n, 'entries' => []];
                    $keys[$ctaCode] = true;
                    $groups[$ctaCode] ??= ['code' => $ctaCode, 'name' => 'Translation difference', 'type' => 'equity'];
                }
            }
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
        return ['scheme' => $scheme, 'as_of' => $asOf, 'companies' => $companies, 'currency' => $currency, 'rows' => $rows, 'unmapped' => $unmapped, 'intercompany' => $intercompany];
    }

    /** Links that are not matched: one-sided or disagreeing, as in Ledger::intercompanyCheck. */
    public function intercompanyCheck(array $companies, ?string $asOf = null): array
    {
        $companies = array_values(array_unique($companies));
        foreach ($companies as $c) {
            $st = $this->db->prepare('SELECT 1 FROM companies WHERE id = ?');
            $st->execute([$c]);
            if (!$st->fetchColumn()) {
                throw new LedgerException('unknown_company', "unknown company $c");
            }
        }
        if ($asOf !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf) !== 1) {
            throw new LedgerException('bad_date', 'as_of must be YYYY-MM-DD');
        }
        return $companies === [] ? [] : $this->problems($this->lines('group', $companies, $asOf));
    }

    /**
     * Per link: the companies that took part, the net of its intercompany role lines per company, and its status.
     *
     * @return array<string,array{status:string,difference:int,companies:array<string,int>,pl:int,plCompanies:array<string,bool>}>
     */
    private function links(array $lines): array
    {
        $links = [];
        foreach ($lines as $l) {
            if ($l['link'] === null) {
                continue;
            }
            $k = &$links[$l['link']];
            $k ??= ['status' => '', 'difference' => 0, 'companies' => [], 'pl' => 0, 'plCompanies' => []];
            $k['companies'][$l['company']] ??= 0;
            if (in_array($l['role'], self::IC_ROLES, true)) {
                $k['companies'][$l['company']] = Money::add($k['companies'][$l['company']], $l['net']);
                $k['difference'] = Money::add($k['difference'], $l['net']);
            } elseif (in_array($l['type'], ['income', 'expense'], true)) {
                $k['pl'] = Money::add($k['pl'], $l['net']);
                $k['plCompanies'][$l['company']] = true;
            }
            unset($k);
        }
        foreach ($links as &$k) {
            $k['status'] = count($k['companies']) < 2 ? 'one_sided' : ($k['difference'] !== 0 ? 'mismatch' : 'matched');
        }
        unset($k);
        ksort($links, SORT_STRING);
        return $links;
    }

    private function problems(array $lines): array
    {
        $out = [];
        foreach ($this->links($lines) as $id => $k) {
            if ($k['status'] === 'matched') {
                continue;
            }
            $out[] = ['link' => (string) $id, 'status' => $k['status'], 'difference' => Money::format($k['difference']),
                'companies' => array_map(fn ($n) => Money::format($n), $k['companies'])];
        }
        return $out;
    }

    /** Lines (link + account) to leave out: intercompany role lines of matched links, and cancelling income/expense. */
    private function eliminations(array $lines): array
    {
        $links = $this->links($lines);
        $skip = [];
        foreach ($lines as $l) {
            $k = $links[$l['link'] ?? ''] ?? null;
            if ($k === null || $k['status'] !== 'matched') {
                continue;
            }
            $ic = in_array($l['role'], self::IC_ROLES, true);
            $pl = in_array($l['type'], ['income', 'expense'], true) && $k['pl'] === 0 && count($k['plCompanies']) >= 2;
            if ($ic || $pl) {
                $skip[$l['link'] . "\0" . $l['account']] = true;
            }
        }
        return $skip;
    }

    /** One row per company account and entry: the net (debit minus credit) of that entry on that account. */
    private function lines(string $scheme, array $companies, ?string $asOf, ?string $from = null, bool $withClose = true): array
    {
        $in = implode(',', array_fill(0, count($companies), '?'));
        $sql = "SELECT a.company_id AS company, a.id AS account, a.code, a.name, a.type, a.role, m.group_code AS grp, j.id AS journal, j.link,
                       COALESCE(SUM(l.debit), 0) AS d, COALESCE(SUM(l.credit), 0) AS c
                FROM accounts a
                JOIN lines l ON l.account = a.id
                JOIN journals j ON j.id = l.journal_id AND j.status = 'posted'" . ($asOf !== null ? ' AND j.date <= ?' : '') . ($from !== null ? ' AND j.date >= ?' : '') . ($withClose ? '' : " AND (j.source_kind IS NULL OR j.source_kind <> 'year_close')") . "
                LEFT JOIN chart_maps m ON m.account_id = a.id AND m.scheme = ?
                WHERE a.company_id IN ($in)
                GROUP BY a.id, j.id ORDER BY a.company_id, a.code, j.seq";
        $args = $asOf !== null ? [$asOf] : [];
        if ($from !== null) {
            $args[] = $from;
        }
        $args[] = $scheme;
        $st = $this->db->prepare($sql);
        $st->execute(array_merge($args, $companies));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['company' => $r['company'], 'account' => $r['account'], 'code' => $r['code'], 'name' => $r['name'], 'type' => $r['type'], 'role' => $r['role'], 'link' => $r['link'],
                'group' => $r['grp'], 'journal' => $r['journal'], 'net' => (int) $r['d'] - (int) $r['c']];
        }
        return $out;
    }
}
