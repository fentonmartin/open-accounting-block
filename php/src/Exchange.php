<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use PDO;

/**
 * Export and import of the whole installation (several companies) in the exchange format.
 *
 * A single company alone is a plain single-company document (Ledger::export on company($id)). The whole
 * installation adds the optional top-level keys `companies`, `group_accounts`, `chart_maps` and `rates`, and a
 * `company` key on every account and entry. Import creates what is missing, matches accounts by (company, id) and
 * entries by (company, key), and reports every row as created, unchanged, replaced or rejected.
 */
final class Exchange
{
    public static function exportAll(Ledger $ledger, PDO $db, ChartMaps $maps, Rates $rates, string $currency, array $meta): array
    {
        $accounts = [];
        $journals = [];
        foreach (Companies::all($db) as $co) {
            $one = $ledger->company($co['id'])->export($currency);
            foreach ($one['accounts'] as $a) {
                $accounts[] = ['company' => $co['id']] + $a;
            }
            foreach ($one['journals'] as $j) {
                $journals[] = ['company' => $co['id']] + $j;
            }
        }
        $companies = array_map(function ($c) {
            $o = ['id' => $c['id'], 'name' => $c['name']];
            if ($c['currency'] !== null) {
                $o['currency'] = $c['currency'];
            }
            $o['active'] = $c['active'];
            return $o;
        }, Companies::all($db));
        return ['format' => 'open-accounting-block', 'version' => 1, 'currency' => $currency,
            'meta' => $meta + ['generator' => 'open-accounting-block/php'],
            'companies' => $companies, 'group_accounts' => $maps->groupAccounts(), 'chart_maps' => $maps->all(), 'rates' => $rates->all(),
            'accounts' => $accounts, 'journals' => $journals];
    }

    /** @return array{companies:array,group_accounts:array,chart_maps:array,rates:array,books:array} */
    public static function importAll(Ledger $ledger, PDO $db, ChartMaps $maps, Rates $rates, array $doc, bool $dryRun): array
    {
        if (($doc['format'] ?? null) !== 'open-accounting-block' || ($doc['version'] ?? null) !== 1) {
            throw new LedgerException('bad_document', 'not an open-accounting-block version 1 document');
        }
        if ($db->inTransaction()) {
            throw new LedgerException('bad_document', 'importAll cannot run inside another transaction');
        }
        $report = ['companies' => [], 'group_accounts' => [], 'chart_maps' => [], 'rates' => [], 'books' => []];
        $db->beginTransaction();
        try {
            self::run($ledger, $db, $maps, $rates, $doc, $report);
            $dryRun ? $db->rollBack() : $db->commit();
        } catch (\Throwable $t) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $t;
        }
        return $report;
    }

    private static function run(Ledger $ledger, PDO $db, ChartMaps $maps, Rates $rates, array $doc, array &$report): void
    {
        // 1. companies
        $declared = [Companies::DEFAULT_ID => true];
        foreach ($doc['companies'] ?? [] as $c) {
            $id = $c['id'] ?? null;
            if (!is_string($id)) {
                throw new LedgerException('bad_document', 'a company needs an id');
            }
            $declared[$id] = true;
            $have = null;
            foreach (Companies::all($db) as $x) {
                if ($x['id'] === $id) {
                    $have = $x;
                }
            }
            if ($have === null) {
                Companies::add($db, $c);
                $report['companies'][$id] = 'created';
            } elseif (($c['currency'] ?? null) !== $have['currency'] && $id !== Companies::DEFAULT_ID) {
                $report['companies'][$id] = 'rejected: currency differs';
            } elseif (($c['name'] ?? $have['name']) === $have['name'] && (bool) ($c['active'] ?? true) === $have['active']) {
                $report['companies'][$id] = 'unchanged';
            } else {
                $db->prepare('UPDATE companies SET name = ?, active = ? WHERE id = ?')->execute([$c['name'] ?? $have['name'], ($c['active'] ?? true) ? 1 : 0, $id]);
                $report['companies'][$id] = 'replaced';
            }
        }

        // 2. split by company and refuse an id shared by two companies
        $split = [];
        $owner = ['accounts' => [], 'journals' => []];
        foreach (['accounts', 'journals'] as $kind) {
            foreach ($doc[$kind] ?? [] as $row) {
                $co = $row['company'] ?? Companies::DEFAULT_ID;
                if (!is_string($co) || !isset($declared[$co]) && !Companies::exists($db, $co)) {
                    throw new LedgerException('unknown_company', 'a ' . $kind . ' row names the company ' . json_encode($co) . ', which the document does not declare');
                }
                $id = $row['id'] ?? null;
                if (is_string($id)) {
                    if (isset($owner[$kind][$id]) && $owner[$kind][$id] !== $co) {
                        throw new LedgerException('bad_document', "$kind id $id is used by two companies");
                    }
                    $owner[$kind][$id] = $co;
                    $st = $db->prepare("SELECT company_id FROM $kind WHERE id = ?");
                    $st->execute([$id]);
                    $held = $st->fetchColumn();
                    if ($held !== false && $held !== $co) {
                        throw new LedgerException('bad_document', "$kind id $id already belongs to company $held");
                    }
                }
                unset($row['company']);
                $split[$co][$kind][] = $row;
            }
        }

        // 3. each company's books, through the same import a single company uses
        foreach ($split as $co => $rows) {
            $report['books'][$co] = $ledger->company($co)->import([
                'format' => 'open-accounting-block', 'version' => 1, 'currency' => $doc['currency'] ?? 'XXX',
                'accounts' => $rows['accounts'] ?? [], 'journals' => $rows['journals'] ?? [],
            ]);
        }

        // 4. group chart, mappings, rates
        $haveGroup = [];
        foreach ($maps->groupAccounts() as $g) {
            $haveGroup[$g['code']] = $g;
        }
        foreach ($doc['group_accounts'] ?? [] as $g) {
            $code = (string) ($g['code'] ?? '');
            if (!isset($haveGroup[$code])) {
                $maps->addGroupAccount($g);
                $report['group_accounts'][$code] = 'created';
            } else {
                $same = $haveGroup[$code]['name'] === ($g['name'] ?? null) && $haveGroup[$code]['type'] === ($g['type'] ?? null);
                $report['group_accounts'][$code] = $same ? 'unchanged' : 'rejected: differs';
            }
        }
        $haveMap = [];
        foreach ($maps->all() as $m) {
            $haveMap[$m['scheme'] . '|' . $m['account']] = $m['group'];
        }
        foreach ($doc['chart_maps'] ?? [] as $m) {
            $name = ($m['scheme'] ?? '') . '/' . ($m['company'] ?? '') . '/' . ($m['account'] ?? '');
            $slot = ($m['scheme'] ?? '') . '|' . ($m['account'] ?? '');
            if (($haveMap[$slot] ?? null) === ($m['group'] ?? null)) {
                $report['chart_maps'][$name] = 'unchanged';
                continue;
            }
            $maps->map((string) $m['scheme'], (string) $m['company'], (string) $m['account'], (string) $m['group']);
            $report['chart_maps'][$name] = isset($haveMap[$slot]) ? 'replaced' : 'created';
        }
        $haveRate = [];
        foreach ($rates->all() as $r) {
            $haveRate[$r['from'] . $r['to'] . $r['kind'] . $r['date']] = $r['rate'];
        }
        foreach ($doc['rates'] ?? [] as $r) {
            $name = ($r['from'] ?? '') . '/' . ($r['to'] ?? '') . '/' . ($r['kind'] ?? '') . '/' . ($r['date'] ?? '');
            $slot = ($r['from'] ?? '') . ($r['to'] ?? '') . ($r['kind'] ?? '') . ($r['date'] ?? '');
            $rates->set($r);
            $now = null;
            foreach ($rates->all() as $x) {
                if ($x['from'] . $x['to'] . $x['kind'] . $x['date'] === $slot) {
                    $now = $x['rate'];
                }
            }
            $report['rates'][$name] = !isset($haveRate[$slot]) ? 'created' : ($haveRate[$slot] === $now ? 'unchanged' : 'replaced');
        }
    }
}
