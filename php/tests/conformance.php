<?php
declare(strict_types=1);

// Runs every case in spec/conformance/cases against the PHP engine. Any other implementation (a host application's own
// ledger, behind an adapter) runs the same files and must produce the same results.
//   php php/tests/conformance.php            all cases
//   php php/tests/conformance.php reverse    only cases whose id contains the word

require __DIR__ . '/bootstrap.php';

use OpenAccountingBlock\Ledger;
use OpenAccountingBlock\Money;
use OpenAccountingBlock\LedgerException;
use OpenAccountingBlock\Payment;
use OpenAccountingBlock\Cash;
use OpenAccountingBlock\Approvals;
use OpenAccountingBlock\Costing\BatchSerial;
use OpenAccountingBlock\Costing\Fifo;
use OpenAccountingBlock\Costing\PostedCost;
use OpenAccountingBlock\Costing\Oversold;
use OpenAccountingBlock\Costing\Trace;
use OpenAccountingBlock\Costing\MovingAverage;
use OpenAccountingBlock\Purchase;
use OpenAccountingBlock\Sale;
use OpenAccountingBlock\Tax;
use OpenAccountingBlock\Reports;
use OpenAccountingBlock\SaleProfit;
use OpenAccountingBlock\BusinessOverview;
use OpenAccountingBlock\YearClose;
use OpenAccountingBlock\Assets;
use OpenAccountingBlock\Repair;
use OpenAccountingBlock\HealthFix;

$dir = __DIR__ . '/../../spec/conformance/cases';
$only = $argv[1] ?? '';
$files = glob($dir . '/*.json');
sort($files);
$pass = 0;
$fail = [];

function run_case(array $c): void
{
    $l = oab_test_ledger();
    $other = null;
    $books = function (string $side, ?string $company) use ($l, &$other) {
        if ($side === 'b' && $other === null) {
            $other = oab_test_ledger('b');
        }
        $x = $side === 'b' ? $other : $l;
        return $company !== null ? $x->company($company) : $x;
    };
    foreach ($c['accounts'] as $a) {
        $l->addAccount($a);
    }
    $vars = [];
    $resolve = function ($v) use (&$vars) {
        return is_string($v) && str_starts_with($v, '$') ? ($vars[substr($v, 1)] ?? $v) : $v;
    };
    $tb = function (array $t, $view = null) use ($l) {
        $r = ($view ?? $l)->trialBalance($t['as_of'] ?? null, $t['include_zero'] ?? false);
        $got = [];
        foreach ($r['rows'] as $row) {
            $got[$row['code']] = $row['balance'];
        }
        $want = $t['balances'];
        ksort($got);
        ksort($want);
        if ($got !== $want) {
            throw new RuntimeException('trial balance ' . json_encode($got) . ' != ' . json_encode($want));
        }
        if (($t['balanced'] ?? true) !== $r['balanced']) {
            throw new RuntimeException('balanced flag differs');
        }
    };
    foreach ($c['steps'] as $i => $s) {
        $label = "step $i ({$s['op']})";
        $want = $s['error'] ?? null;
        try {
            $sc = isset($s['company']) && $s['op'] !== 'map_account' ? $l->company($s['company']) : $l;
            switch ($s['op']) {
                case 'record':
                    $r = $sc->record($s['entry']);
                    if (($s['result'] ?? 'created') !== $r['result']) {
                        throw new RuntimeException("expected {$s['result']}, got {$r['result']}");
                    }
                    if (isset($s['save_as'])) {
                        $vars[$s['save_as']] = $r['id'];
                    }
                    break;
                case 'post_draft':
                    $sc->postDraft($resolve($s['id']));
                    break;
                case 'reverse':
                    $id = $sc->reverse($resolve($s['id']), $s['via_document'] ?? false);
                    if (isset($s['save_as'])) {
                        $vars[$s['save_as']] = $id;
                    }
                    if (isset($s['check']['status']) && $sc->journal($id)['status'] !== $s['check']['status']) {
                        throw new RuntimeException('reversal status differs');
                    }
                    if (isset($s['check']['reversal_date']) && $sc->journal($id)['date'] !== $s['check']['reversal_date']) {
                        throw new RuntimeException('reversal is not at the original date');
                    }
                    break;
                case 'amend':
                    $id = $sc->amend($resolve($s['id']), $s['entry'], $s['reason']);
                    if (isset($s['save_as'])) {
                        $vars[$s['save_as']] = $id;
                    }
                    if (isset($s['check'])) {
                        $j = $sc->journal($id);
                        if ($j['amends'] !== $s['check']['amends'] || $j['amend_reason'] !== $s['check']['reason']) {
                            throw new RuntimeException('amendment not linked or reason lost');
                        }
                    }
                    break;
                case 'add_company':
                    $l->addCompany($s['company_def']);
                    break;
                case 'set_mode':
                    $sc->setPostingMode($s['kind'], $s['mode']);
                    break;
                case 'set_automation':
                    $sc->setAutomation($s['enabled'], $s['baseline'] ?? null);
                    break;
                case 'check_policy':
                    if ($sc->policyFor($s['kind'], $s['date']) !== $s['policy']) {
                        throw new RuntimeException('policy differs for ' . $s['kind']);
                    }
                    break;
                case 'record_document':
                    $policy = $sc->policyFor($s['kind'], $s['entry']['date']);
                    if ($policy === 'skipped') {
                        $got = 'skipped';
                    } else {
                        $r = $sc->record(array_merge($s['entry'], ['status' => $policy]));
                        $got = $r['result'];
                        if (isset($s['status']) && $sc->journal($r['id'])['status'] !== $s['status']) {
                            throw new RuntimeException('entry status is ' . $sc->journal($r['id'])['status'] . ', expected ' . $s['status']);
                        }
                        if (isset($s['save_as'])) {
                            $vars[$s['save_as']] = $r['id'];
                        }
                    }
                    if (($s['result'] ?? 'created') !== $got) {
                        throw new RuntimeException("expected {$s['result']}, got $got");
                    }
                    break;
                case 'set_active':
                    $sc->setActive($s['account'], $s['active']);
                    break;
                case 'set_role':
                    $sc->setRole($s['account'], $s['role']);
                    break;
                case 'add_account':
                    $sc->addAccount($s['account']);
                    break;
                case 'delete_account':
                    $sc->deleteAccount($s['account']);
                    break;
                case 'change_type':
                    $sc->changeType($s['account'], $s['type']);
                    break;
                case 'import_chart':
                    $rep = $sc->importChart(Ledger::dataFile('charts', $s['chart']));
                    $set = array_unique(array_values($rep));
                    if ($set !== [$s['result']]) {
                        throw new RuntimeException('chart import gave ' . json_encode($set) . ", expected all {$s['result']}");
                    }
                    break;
                case 'apply_pack':
                    $rep = $sc->applyPack(Ledger::dataFile('packs', $s['pack']));
                    $count = array_count_values($rep);
                    foreach ($s['result'] as $k => $n) {
                        if (($count[$k] ?? 0) !== $n) {
                            throw new RuntimeException("pack result $k: expected $n, got " . ($count[$k] ?? 0));
                        }
                    }
                    break;
                case 'check_tax_code':
                    if ($sc->taxCode($s['account']) !== $s['tax_code']) {
                        throw new RuntimeException('tax code differs on ' . $s['account']);
                    }
                    break;
                case 'check_account_exists':
                    if ($sc->hasAccount($s['account']) !== $s['exists']) {
                        throw new RuntimeException('account existence differs: ' . $s['account']);
                    }
                    break;
                case 'check_role':
                    if (($sc->accountByRole($s['role'])['id'] ?? null) !== $s['account']) {
                        throw new RuntimeException('role not on ' . $s['account']);
                    }
                    break;
                case 'check_trial_balance':
                    $tb($s, $sc);
                    break;
                case 'count_entries':
                    $n = count($sc->export('XXX')['journals']);
                    if ($n !== $s['count']) {
                        throw new RuntimeException("expected {$s['count']} entries, found $n");
                    }
                    break;
                case 'round_trip':
                    $doc = $sc->export('IDR');
                    $copy = oab_test_ledger('b');
                    $rep = $copy->import($doc);
                    foreach ($rep['journals'] as $k => $v) {
                        if ($v !== 'created') {
                            throw new RuntimeException("import of $k gave $v");
                        }
                    }
                    if ($copy->trialBalance() !== $sc->trialBalance()) {
                        throw new RuntimeException('trial balance differs after import');
                    }
                    $again = $copy->import($doc);
                    foreach (array_merge($again['accounts'], $again['journals']) as $k => $v) {
                        if ($v !== 'unchanged') {
                            throw new RuntimeException("second import of $k gave $v");
                        }
                    }
                    break;
                case 'round_trip_all':
                    $doc = $l->exportAll('IDR');
                    $copy = oab_test_ledger('b');
                    $dry = $copy->importAll($doc, true);
                    if ($copy->companies() !== [['id' => 'default', 'name' => 'Default company', 'currency' => null, 'active' => true]] || $dry['companies']['co-a'] !== 'created') {
                        throw new RuntimeException('a dry run wrote something or did not report it');
                    }
                    $rep = $copy->importAll($doc);
                    foreach ($rep['books'] as $cid => $b) {
                        foreach (array_merge($b['accounts'], $b['journals']) as $k => $v) {
                            if ($v !== 'created') {
                                throw new RuntimeException("import of $cid $k gave $v");
                            }
                        }
                    }
                    foreach ($l->companies() as $co) {
                        if ($copy->company($co['id'])->trialBalance() !== $l->company($co['id'])->trialBalance()) {
                            throw new RuntimeException('trial balance of ' . $co['id'] . ' differs after import');
                        }
                    }
                    if ($copy->intercompanyCheck(['co-a', 'co-b']) !== $l->intercompanyCheck(['co-a', 'co-b'])
                        || $copy->groupBalances('group', ['co-a', 'co-b']) !== $l->groupBalances('group', ['co-a', 'co-b'])
                        || $copy->exportAll('IDR') !== $doc) {
                        throw new RuntimeException('links, group balances or the export differ after import');
                    }
                    $again = $copy->importAll($doc);
                    $flat = array_merge($again['companies'], $again['group_accounts'], $again['chart_maps'], $again['rates']);
                    foreach ($again['books'] as $b) {
                        $flat = array_merge($flat, $b['accounts'], $b['journals']);
                    }
                    foreach ($flat as $k => $v) {
                        if ($v !== 'unchanged') {
                            throw new RuntimeException("second import of $k gave $v");
                        }
                    }
                    break;
                case 'import_all_doc':
                    (oab_test_ledger())->importAll($s['doc']);
                    break;
                case 'add_group_account':
                    $l->addGroupAccount($s['group_def']);
                    break;
                case 'map_account':
                    $l->mapAccount($s['scheme'], $s['company'], $s['account'], $s['group']);
                    break;
                case 'check_unmapped':
                    $got = array_map(fn ($r) => ['company' => $r['company'], 'code' => $r['code'], 'balance' => $r['balance']], $l->unmapped($s['scheme'], $s['companies']));
                    if ($got !== $s['rows']) {
                        throw new RuntimeException('unmapped ' . json_encode($got) . ' != ' . json_encode($s['rows']));
                    }
                    break;
                case 'check_group_balances':
                    $r = $l->groupBalances($s['scheme'], $s['companies'], $s['as_of'] ?? null);
                    $gotRows = [];
                    foreach ($r['rows'] as $row) {
                        $gotRows[$row['code']] = $row['balance'];
                    }
                    $wantRows = $s['balances'];
                    ksort($gotRows);
                    ksort($wantRows);
                    if ($gotRows !== $wantRows || $r['unmapped'] !== $s['unmapped']) {
                        throw new RuntimeException('group balances ' . json_encode($gotRows) . ' unmapped ' . $r['unmapped'] . ' != ' . json_encode($wantRows) . ' ' . $s['unmapped']);
                    }
                    break;
                case 'sync_document':
                case 'delete_document':
                    $docs = $sc->documents();
                    $got = $s['op'] === 'sync_document' ? $docs->sync($s['kind'], (string) $s['id'], $s['revision'], $s['entries']) : $docs->delete($s['kind'], (string) $s['id']);
                    foreach ($s['result'] ?? [] as $k => $n) {
                        if (($got[$k] ?? null) !== $n) {
                            throw new RuntimeException("document result $k: expected $n, got " . json_encode($got));
                        }
                    }
                    break;
                case 'tax_summary':
                    $got = Tax::summary($s['documents'], $s['from'] ?? null, $s['to'] ?? null);
                    if ($got !== $s['expect']) {
                        throw new RuntimeException('tax summary ' . json_encode($got) . ' != ' . json_encode($s['expect']));
                    }
                    break;
                case 'tax_matches_ledger':
                    foreach ($s['documents'] as $d) {
                        $posted = $d;
                        unset($posted['lines']);
                        $posted['tax'] = Money::format(Tax::documentTax($d));
                        $isSale = $d['kind'] === 'sale';
                        $made = $isSale ? Sale::entries($sc, $posted) : Sale::returnEntries($sc, $posted);
                        $sc->documents()->sync($isSale ? 'sales' : 'sale_returns', (string) $d['id'], 1, $made);
                    }
                    $got = Tax::summary($s['documents'])['output_tax'];
                    $payable = 0;
                    foreach ($sc->trialBalance()['rows'] as $row) {
                        if (($sc->accountByRole('tax_payable')['code'] ?? null) === $row['code']) {
                            $payable = -Money::parse($row['balance']);
                        }
                    }
                    if ($got !== $s['expect_output_tax'] || Money::format($payable) !== $got) {
                        throw new RuntimeException("output tax $got, ledger tax payable " . Money::format($payable) . ", expected {$s['expect_output_tax']}");
                    }
                    break;
                case 'plant':
                    // Test helper: write straight into storage, past every rule, to make a damaged ledger.
                    $ref = new ReflectionProperty(Ledger::class, 'db');
                    $db = $ref->getValue($l);
                    $db->exec('PRAGMA foreign_keys = OFF');
                    $co = $s['company'] ?? 'default';
                    if (isset($s['journal'])) {
                        $j = $s['journal'];
                        $db->prepare('INSERT INTO journals (company_id, id, key, date, status, source_kind, source_id) VALUES (?,?,?,?,?,?,?)')
                            ->execute([$co, $j['id'], 'planted:' . $j['id'], $j['date'], $j['status'] ?? 'posted', $j['source_kind'] ?? null, $j['source_id'] ?? null]);
                        foreach ($j['lines'] as $n => $ln) {
                            $db->prepare('INSERT INTO lines (journal_id, n, account, debit, credit) VALUES (?,?,?,?,?)')
                                ->execute([$j['id'], $n + 1, $ln['account'], Money::parse($ln['debit']), Money::parse($ln['credit'])]);
                        }
                    }
                    if (isset($s['set_parent'])) {
                        $db->prepare('UPDATE accounts SET parent = ? WHERE id = ?')->execute([$s['set_parent']['parent'], $s['set_parent']['account']]);
                    }
                    if (isset($s['set_type'])) {
                        $db->prepare('UPDATE accounts SET type = ? WHERE id = ?')->execute([$s['set_type']['type'], $s['set_type']['account']]);
                    }
                    $db->exec('PRAGMA foreign_keys = ON');
                    break;
                case 'bank_link':
                    $sc->bankAccounts()->link($s['bank']);
                    break;
                case 'bank_allow_negative':
                    $sc->bankAccounts()->setAllowNegative($s['allow']);
                    break;
                case 'bank_adjust':
                    $got = $sc->bankAccounts()->adjust($s['bank'], $s['balance'], $s['date'], $s['reason'] ?? '', $s['options'] ?? []);
                    foreach ($s['want'] ?? [] as $k => $v) {
                        if ($got[$k] !== $v) {
                            throw new RuntimeException("adjust $k: expected " . json_encode($v) . ', got ' . json_encode($got[$k]));
                        }
                    }
                    break;
                case 'bank_transfer':
                    $sc->bankAccounts()->transfer($s['transfer']);
                    break;
                case 'check_bank':
                    $b = $sc->bankAccounts();
                    foreach ($s['balances'] ?? [] as $bid => $v) {
                        if ($b->balance($bid) !== $v) {
                            throw new RuntimeException("bank $bid balance " . $b->balance($bid) . ", expected $v");
                        }
                    }
                    foreach ($s['history'] ?? [] as $bid => $rows) {
                        $got = array_map(fn ($r) => array_intersect_key($r, $rows[0] ?? []), $b->adjustments($bid));
                        if ($got !== $rows) {
                            throw new RuntimeException("history $bid " . json_encode($got) . ' != ' . json_encode($rows));
                        }
                    }
                    if (isset($s['virtual'])) {
                        $v = array_column($b->accounts(), 'virtual', 'id');
                        if ($v !== $s['virtual']) {
                            throw new RuntimeException('virtual flags ' . json_encode($v));
                        }
                    }
                    break;
                case 'recon_import':
                    if (isset($s['csv'])) {
                        $sc->reconciliation()->importCsv($s['statement_id'], $s['bank'], $s['csv'], $s['name'] ?? null);
                    } else {
                        $sc->reconciliation()->import($s['statement']);
                    }
                    break;
                case 'recon_auto':
                    $got = $sc->reconciliation()->autoMatch($s['statement_id'], $s['options'] ?? []);
                    if (isset($s['matched']) && $got !== $s['matched']) {
                        throw new RuntimeException("auto-match matched $got, expected {$s['matched']}");
                    }
                    break;
                case 'recon_match':
                    $sc->reconciliation()->match($s['statement_id'], $s['line'], $s['entry']);
                    break;
                case 'recon_unmatch':
                    $sc->reconciliation()->unmatch($s['statement_id'], $s['line']);
                    break;
                case 'recon_ignore':
                    $sc->reconciliation()->ignore($s['statement_id'], $s['line']);
                    break;
                case 'recon_finish':
                    $sc->reconciliation()->finish($s['statement_id']);
                    break;
                case 'check_recon':
                    $r = $sc->reconciliation()->report($s['statement_id']);
                    $got = ['status' => $r['status'], 'counts' => $r['counts'], 'difference' => $r['difference'], 'matched_total' => $r['matched_total'], 'ignored_total' => $r['ignored_total'],
                        'outstanding' => array_column($r['outstanding'], 'key'), 'matches' => array_column($r['lines'], 'entry', 'n')];
                    foreach ($s['expect'] as $k => $v) {
                        $g = $k === 'matches' ? array_filter($got['matches'], fn ($e) => $e !== null) : $got[$k];
                        if ($k === 'matches') {
                            $v = array_combine(array_map('intval', array_keys($v)), array_values($v));
                        }
                        if ($g !== $v) {
                            throw new RuntimeException("recon $k: expected " . json_encode($v) . ', got ' . json_encode($g));
                        }
                    }
                    break;
                case 'check_health':
                    $opts = array_intersect_key($s, array_flip(['documents', 'inventory', 'stock_value', 'sale_costs', 'should_have']));
                    $found = $sc->health($opts)['findings'];
                    $got = array_map(fn ($f) => [$f['check'], $f['subject'], $f['fix']], $found);
                    if ($got !== $s['expect']) {
                        throw new RuntimeException('health gave ' . json_encode($got) . ', expected ' . json_encode($s['expect']));
                    }
                    foreach ($s['detail'] ?? [] as $subject => $fields) {
                        foreach ($found as $f) {
                            if ($f['subject'] === $subject) {
                                foreach ($fields as $k => $v) {
                                    if (($f[$k] ?? null) !== $v) {
                                        throw new RuntimeException("finding $subject: $k is " . json_encode($f[$k] ?? null) . ', expected ' . json_encode($v));
                                    }
                                }
                            }
                        }
                    }
                    break;
                case 'check_advice':
                    $opts = array_intersect_key($s, array_flip(['documents', 'inventory', 'stock_value', 'sale_costs', 'should_have']));
                    $adv = $sc->advice($s['lang'] ?? 'en', $opts);
                    $got = array_map(fn ($c) => [$c['check'], $c['light']], $adv['checks']);
                    if ($got !== $s['expect'] || $adv['light'] !== $s['light']) {
                        throw new RuntimeException('advice gave ' . $adv['light'] . ' ' . json_encode($got) . ', expected ' . $s['light'] . ' ' . json_encode($s['expect']));
                    }
                    foreach ($s['detail'] ?? [] as $check => $fields) {
                        $c = array_values(array_filter($adv['checks'], fn ($x) => $x['check'] === $check))[0];
                        foreach ($fields as $k => $v) {
                            if (($c[$k] ?? null) !== $v) {
                                throw new RuntimeException("advice $check: $k is " . json_encode($c[$k] ?? null) . ', expected ' . json_encode($v));
                            }
                        }
                    }
                    foreach ($s['says'] ?? [] as $check => $parts) {
                        $c = array_values(array_filter($adv['checks'], fn ($x) => $x['check'] === $check))[0];
                        foreach ($parts as $part => $needle) {
                            if (!str_contains($c[$part], $needle)) {
                                throw new RuntimeException("advice $check $part lacks \"$needle\": {$c[$part]}");
                            }
                        }
                    }
                    break;
                case 'check_nightly':
                    $opts = array_intersect_key($s, array_flip(['documents', 'inventory', 'stock_value', 'sale_costs', 'should_have']));
                    $got = $sc->healthNightly($opts, $s['at'] ?? null);
                    if ($got !== $s['expect']) {
                        throw new RuntimeException('nightly gave ' . json_encode($got) . ', expected ' . json_encode($s['expect']));
                    }
                    if ($sc->lastHealth() !== $s['expect']) {
                        throw new RuntimeException('last summary is ' . json_encode($sc->lastHealth()));
                    }
                    break;
                case 'repair_reclassify':
                case 'repair_reverse':
                    $do = $s['op'] === 'repair_reclassify'
                        ? fn () => Repair::reclassify($sc, $s['lines'], $s['to'], array_intersect_key($s, array_flip(['date', 'reason'])))
                        : fn () => Repair::reverse($sc, $s['kind'], (string) $s['id']);
                    if ($s['preview'] ?? false) {
                        $p = $sc->preview($do);
                        $got = $p['result'];
                        $effects = array_column($p['changes'], 'net', 'code');
                        $wantFx = $s['changes'] ?? [];
                        ksort($effects);
                        ksort($wantFx);
                        if ($effects !== $wantFx) {
                            throw new RuntimeException('preview effect ' . json_encode($effects) . ' != ' . json_encode($wantFx));
                        }
                    } else {
                        $got = $do();
                    }
                    foreach ($s['result'] ?? [] as $k => $n) {
                        $v = $got[$k] ?? null;
                        $v = is_array($v) ? count($v) : $v;
                        if ($v !== $n) {
                            throw new RuntimeException("repair result $k: expected $n, got " . json_encode($got));
                        }
                    }
                    break;
                case 'fix_header':
                case 'fix_inventory':
                    $do = $s['op'] === 'fix_header'
                        ? fn () => HealthFix::fixHeader($sc instanceof \OpenAccountingBlock\CompanyBooks ? $sc->ledger() : $sc, $s['account'], array_intersect_key($s, array_flip(['date', 'reason'])))
                        : fn () => HealthFix::fixInventory($sc instanceof \OpenAccountingBlock\CompanyBooks ? $sc->ledger() : $sc, array_intersect_key($s, array_flip(['date', 'reason'])));
                    if ($s['preview'] ?? false) {
                        $p = $sc->preview($do);
                        $got = $p['result'];
                        $effects = array_column($p['changes'], 'net', 'code');
                        $wantFx = $s['changes'] ?? [];
                        ksort($effects);
                        ksort($wantFx);
                        if ($effects !== $wantFx) {
                            throw new RuntimeException('preview effect ' . json_encode($effects) . ' != ' . json_encode($wantFx));
                        }
                    } else {
                        $got = $do();
                    }
                    foreach ($s['result'] ?? [] as $k => $n) {
                        $v = $got[$k] ?? null;
                        $v = is_array($v) ? ($k === 'unresolved' ? $v : count($v)) : $v;
                        if ($v !== $n) {
                            throw new RuntimeException("fix result $k: expected " . json_encode($n) . ', got ' . json_encode($got));
                        }
                    }
                    break;
                case 'sync_asset':
                    $got = $sc->documents()->sync(Assets::documentKind($s['step']), (string) $s['id'], $s['revision'] ?? 1, Assets::entries($sc, $s['step'], $s['document'] + ['id' => $s['id']]));
                    foreach ($s['result'] ?? [] as $k => $n) {
                        if (($got[$k] ?? null) !== $n) {
                            throw new RuntimeException("asset result $k: expected $n, got " . json_encode($got));
                        }
                    }
                    break;
                case 'depreciate_assets':
                    $got = Assets::depreciate($sc, $s['assets'], $s['month']);
                    foreach ($s['expect'] ?? [] as $k => $v) {
                        if ($got[$k] !== $v) {
                            throw new RuntimeException("depreciate $k: expected " . json_encode($v) . ', got ' . json_encode($got));
                        }
                    }
                    break;
                case 'check_asset_entries':
                    $got = array_map(fn ($e) => array_map(fn ($ln) => [$ln['account'], $ln['debit'], $ln['credit']], $e['lines']), Assets::entries($sc, $s['step'], $s['document']));
                    if ($got !== $s['expect']) {
                        throw new RuntimeException('asset entries ' . json_encode($got) . ' != ' . json_encode($s['expect']));
                    }
                    break;
                case 'close_year':
                    $got = YearClose::close($sc, $s['year']);
                    foreach ($s['expect'] ?? [] as $k => $v) {
                        if ($got[$k] !== $v) {
                            throw new RuntimeException("close_year $k: expected " . json_encode($v) . ', got ' . json_encode($got[$k]));
                        }
                    }
                    break;
                case 'check_sale_profit':
                    $net = 0;
                    $commissions = 0;
                    foreach ($s['sales'] as $sale) {
                        $got = SaleProfit::figures($sc, (string) $sale['id'], array_intersect_key($sale, array_flip(['returns', 'expenses', 'commission'])));
                        foreach ($sale['expect'] ?? [] as $k => $v) {
                            if ($got[$k] !== $v) {
                                throw new RuntimeException("sale {$sale['id']} $k: expected " . json_encode($v) . ', got ' . json_encode($got[$k]));
                            }
                        }
                        $net = Money::add($net, Money::parse($got['net_profit']));
                        $commissions = Money::add($commissions, Money::parse($got['commission']));
                    }
                    if (isset($s['equals_profit_loss'])) {
                        $pl = Reports::profitAndLoss($sc, $s['equals_profit_loss']['from'], $s['equals_profit_loss']['to']);
                        $sum = Money::format(Money::add($net, $commissions));
                        if ($sum !== $pl['net_profit']) {
                            throw new RuntimeException("per-sale profit plus commissions $sum != profit and loss {$pl['net_profit']}");
                        }
                    }
                    break;
                case 'check_overview':
                    $got = BusinessOverview::overview($sc, array_intersect_key($s, array_flip(['from', 'to', 'compare', 'cash'])));
                    foreach ($s['want'] as $k => $exp) {
                        $sub = $got[$k] ?? null;
                        if (is_array($exp) && !array_is_list($exp) && is_array($sub)) {
                            $sub = array_intersect_key($sub, $exp);
                            ksort($sub);
                            ksort($exp);
                        }
                        if ($sub !== $exp) {
                            throw new RuntimeException("overview $k: expected " . json_encode($exp) . ', got ' . json_encode($sub));
                        }
                    }
                    break;
                case 'check_profit_loss':
                    $got = Reports::profitAndLoss($sc, $s['from'], $s['to']);
                    unset($got['names'], $got['from'], $got['to']);
                    if ($got !== $s['expect']) {
                        throw new RuntimeException('profit and loss ' . json_encode($got) . ' != ' . json_encode($s['expect']));
                    }
                    break;
                case 'check_balance_sheet':
                    $got = Reports::balanceSheet($sc, $s['as_of']);
                    unset($got['names'], $got['as_of']);
                    if ($got !== $s['expect']) {
                        throw new RuntimeException('balance sheet ' . json_encode($got) . ' != ' . json_encode($s['expect']));
                    }
                    break;
                case 'check_tax_filing':
                    $got = Tax::filing($sc, $s['from'] ?? null, $s['to'] ?? null, $s['formulas'] ?? []);
                    if ($got !== $s['expect']) {
                        throw new RuntimeException('tax filing ' . json_encode($got) . ' != ' . json_encode($s['expect']));
                    }
                    break;
                case 'check_sale_entries':
                    $made = $s['kind'] === 'sale' ? Sale::entries($sc, $s['document']) : Sale::returnEntries($sc, $s['document']);
                    $got = [];
                    foreach ($made as $e) {
                        $lines = [];
                        foreach ($e['lines'] as $ln) {
                            $role = null;
                            foreach (['receivable', 'revenue', 'returns', 'tax_payable', 'shipping', 'cogs', 'inventory'] as $r) {
                                if (($sc->accountByRole($r)['id'] ?? null) === $ln['account']) {
                                    $role = $r;
                                }
                            }
                            $lines[] = [$role, $ln['debit'], $ln['credit']];
                        }
                        $got[] = ['lines' => $lines];
                    }
                    if ($got !== $s['expect']) {
                        throw new RuntimeException('sale entries ' . json_encode($got) . ' != ' . json_encode($s['expect']));
                    }
                    break;
                case 'sync_sale':
                    $made = $s['kind'] === 'sale' ? Sale::entries($sc, $s['document']) : Sale::returnEntries($sc, $s['document']);
                    $got = $sc->documents()->sync($s['kind'] === 'sale' ? 'sales' : 'sale_returns', (string) $s['id'], $s['revision'], $made);
                    foreach ($s['result'] ?? [] as $k => $n) {
                        if (($got[$k] ?? null) !== $n) {
                            throw new RuntimeException("sale result $k: expected $n, got " . json_encode($got));
                        }
                    }
                    break;
                case 'check_purchase_entries':
                case 'sync_purchase':
                    $made = $s['kind'] === 'purchase' ? Purchase::entries($sc, $s['document']) : Purchase::returnEntries($sc, $s['document']);
                    if ($s['op'] === 'sync_purchase') {
                        $got = $sc->documents()->sync($s['kind'] === 'purchase' ? 'purchases' : 'purchase_returns', (string) $s['id'], $s['revision'], $made);
                        foreach ($s['result'] ?? [] as $k => $n) {
                            if (($got[$k] ?? null) !== $n) {
                                throw new RuntimeException("purchase result $k: expected $n, got " . json_encode($got));
                            }
                        }
                        break;
                    }
                    $got = [];
                    foreach ($made as $e) {
                        $lines = [];
                        foreach ($e['lines'] as $ln) {
                            $role = null;
                            foreach (['inventory', 'payable'] as $r) {
                                if (($sc->accountByRole($r)['id'] ?? null) === $ln['account']) {
                                    $role = $r;
                                }
                            }
                            $lines[] = [$role, $ln['debit'], $ln['credit']];
                        }
                        $got[] = ['lines' => $lines];
                    }
                    if ($got !== $s['expect']) {
                        throw new RuntimeException('purchase entries ' . json_encode($got) . ' != ' . json_encode($s['expect']));
                    }
                    break;
                case 'check_payment_entries':
                    $got = [];
                    foreach (Payment::entries($sc, $s['kind'], $s['document']) as $e) {
                        $got[] = ['lines' => array_map(fn ($ln) => [$ln['account'], $ln['debit'], $ln['credit']], $e['lines'])];
                    }
                    if ($got !== $s['expect']) {
                        throw new RuntimeException('payment entries ' . json_encode($got) . ' != ' . json_encode($s['expect']));
                    }
                    break;
                case 'sync_payment':
                    $got = $sc->documents()->sync(Payment::documentKind($s['kind']), (string) $s['id'], $s['revision'], Payment::entries($sc, $s['kind'], $s['document']));
                    foreach ($s['result'] ?? [] as $k => $n) {
                        if (($got[$k] ?? null) !== $n) {
                            throw new RuntimeException("payment result $k: expected $n, got " . json_encode($got));
                        }
                    }
                    break;
                case 'check_cash_entries':
                    $got = [];
                    foreach (Cash::entries($sc, $s['kind'], $s['document']) as $e) {
                        $got[] = ['lines' => array_map(fn ($ln) => [$ln['account'], $ln['debit'], $ln['credit']], $e['lines'])];
                    }
                    if ($got !== $s['expect']) {
                        throw new RuntimeException('cash entries ' . json_encode($got) . ' != ' . json_encode($s['expect']));
                    }
                    break;
                case 'sync_cash':
                    $got = $sc->documents()->sync(Cash::documentKind($s['kind']), Cash::documentId($s['kind'], $s['document'], (string) $s['id']), $s['revision'], Cash::entries($sc, $s['kind'], $s['document']));
                    foreach ($s['result'] ?? [] as $k => $n) {
                        if (($got[$k] ?? null) !== $n) {
                            throw new RuntimeException("cash result $k: expected $n, got " . json_encode($got));
                        }
                    }
                    break;
                case 'check_intercompany':
                    $got = array_map(fn ($r) => ['link' => $r['link'], 'status' => $r['status'], 'difference' => $r['difference']], $l->intercompanyCheck($s['companies'], $s['as_of'] ?? null));
                    if ($got !== $s['rows']) {
                        throw new RuntimeException('intercompany ' . json_encode($got) . ' != ' . json_encode($s['rows']));
                    }
                    break;
                case 'set_rate':
                    $l->setRate($s['rate_def']);
                    break;
                case 'check_consolidated':
                    $opts = array_intersect_key($s, array_flip(['companies', 'scheme', 'as_of', 'unmapped', 'types', 'branch', 'drill', 'eliminate_intercompany', 'group_currency']));
                    $r = $l->consolidatedTrialBalance($opts);
                    if (($s['sums_to_zero'] ?? false) === true) {
                        $all = 0;
                        foreach ($r['rows'] as $row) {
                            $all = \OpenAccountingBlock\Money::add($all, \OpenAccountingBlock\Money::parse($row['total']));
                        }
                        if ($all !== 0) {
                            throw new RuntimeException('combined rows add to ' . \OpenAccountingBlock\Money::format($all) . ', not zero');
                        }
                    }
                    $got = [];
                    foreach ($r['rows'] as $row) {
                        $got[$row['code']] = $row['columns'] + ['total' => $row['total']];
                        if (isset($row['drill'])) {
                            $sum = 0;
                            $ids = [];
                            foreach ($row['drill'] as $d) {
                                $sum = \OpenAccountingBlock\Money::add($sum, \OpenAccountingBlock\Money::parse($d['balance']));
                                foreach ($d['entries'] as $e) {
                                    $ids[$e] = true;
                                }
                            }
                            if (\OpenAccountingBlock\Money::format($sum) !== $row['total']) {
                                throw new RuntimeException('drill-down of ' . $row['code'] . ' does not add up');
                            }
                            if (isset($s['drill_entries'][$row['code']]) && count($ids) !== $s['drill_entries'][$row['code']]) {
                                throw new RuntimeException('drill-down of ' . $row['code'] . ' lists ' . count($ids) . ' entries');
                            }
                        }
                        if (($s['equals_company_sum'] ?? false) === true) {
                            $sum = 0;
                            foreach ($s['companies'] as $cid) {
                                foreach ($l->company($cid)->trialBalance($s['as_of'] ?? null)['rows'] as $tr) {
                                    if ($tr['code'] === $row['code']) {
                                        $sum = \OpenAccountingBlock\Money::add($sum, \OpenAccountingBlock\Money::parse($tr['balance']));
                                    }
                                }
                            }
                            if (\OpenAccountingBlock\Money::format($sum) !== $row['total']) {
                                throw new RuntimeException('combined ' . $row['code'] . ' is not the sum of the company trial balances');
                            }
                        }
                    }
                    ksort($got);
                    $wantRows = $s['rows'];
                    ksort($wantRows);
                    if ($got !== $wantRows) {
                        throw new RuntimeException('consolidated ' . json_encode($got) . ' != ' . json_encode($wantRows));
                    }
                    $gotU = $r['unmapped'] === null ? null : $r['unmapped']['columns'] + ['total' => $r['unmapped']['total']];
                    if ($gotU !== ($s['unmapped_line'] ?? null)) {
                        throw new RuntimeException('unmapped line ' . json_encode($gotU) . ' != ' . json_encode($s['unmapped_line'] ?? null));
                    }
                    break;
                case 'check_consolidated_pl':
                case 'check_consolidated_bs':
                    $opts = array_intersect_key($s, array_flip(['companies', 'scheme', 'from', 'to', 'as_of', 'unmapped', 'branch', 'drill', 'eliminate_intercompany', 'group_currency']));
                    $r = $s['op'] === 'check_consolidated_pl' ? Reports::consolidatedProfitAndLoss($l, $opts) : Reports::consolidatedBalanceSheet($l, $opts);
                    foreach ($s['want'] as $k => $exp) {
                        $got = $r[$k];
                        if (is_array($got) && array_is_list($got)) {
                            $map = [];
                            foreach ($got as $row) {
                                $map[$row['code']] = $row['columns'] + ['total' => $row['total']];
                            }
                            ksort($map);
                            $got = $map;
                            ksort($exp);
                        } elseif (is_array($got) && isset($got['columns'])) {
                            $got = $got['columns'] + ['total' => $got['total']];
                        }
                        if ($got !== $exp) {
                            throw new RuntimeException("$k " . json_encode($got) . ' != ' . json_encode($exp));
                        }
                    }
                    if (($s['equals_company_sum'] ?? false) === true) {
                        $sum = 0;
                        foreach ($s['companies'] as $cid) {
                            $sum = \OpenAccountingBlock\Money::add($sum, \OpenAccountingBlock\Money::parse(Reports::profitAndLoss($l->company($cid), $s['from'], $s['to'])['net_profit']));
                        }
                        if (\OpenAccountingBlock\Money::format($sum) !== $r['net_profit']['total']) {
                            throw new RuntimeException('combined net profit is not the sum of the company reports');
                        }
                    }
                    break;
                case 'check_cost':
                    $got = match ($s['fn']) {
                        'receive' => MovingAverage::receive($s['on_hand'], $s['cost'], $s['quantity'], $s['price'], $s['service'] ?? false),
                        'revise' => MovingAverage::revise($s['on_hand'], $s['cost'], $s['remove'], $s['add']),
                        'landed' => MovingAverage::landed($s['unit_cost'], $s['line_total'], $s['quantity'], $s['grand_total'], $s['line_totals']),
                    };
                    if ($got !== $s['expect']) {
                        throw new RuntimeException("{$s['fn']} gave $got, expected {$s['expect']}");
                    }
                    break;
                case 'set_cost_method':
                    $sc->setCostMethod($s['method']);
                    break;
                case 'check_cost_method':
                    if ($sc->costMethod() !== $s['expect']) {
                        throw new RuntimeException('cost method is ' . $sc->costMethod() . ', expected ' . $s['expect']);
                    }
                    break;
                case 'check_recalculate':
                    $got = PostedCost::recalculate($s['posted'], $s['today']);
                    if ($got !== $s['expect']) {
                        throw new RuntimeException('recalculate gave ' . json_encode($got) . ', expected ' . json_encode($s['expect']));
                    }
                    break;
                case 'recalculate_sale':
                    $got = Sale::recalculate($sc, $s['kind'], $s['id'], $s['revision'], $s['document'], $s['posted'], $s['today']);
                    foreach ($s['expect'] ?? [] as $k => $v) {
                        if ($got['cost'][$k] !== $v) {
                            throw new RuntimeException("recalculate $k: expected " . json_encode($v) . ', got ' . json_encode($got['cost'][$k]));
                        }
                    }
                    foreach ($s['result'] ?? [] as $k => $v) {
                        if (($got['result'][$k] ?? null) !== $v) {
                            throw new RuntimeException("recalculate result $k: expected $v, got " . json_encode($got['result']));
                        }
                    }
                    break;
                case 'check_batch_serial':
                    $got = BatchSerial::price($s['quantity'], $s['product_cost'], $s['batches'], $s['serials'], $s['own_unit'] ?? true, $s['is_return'] ?? false);
                    if ($got !== $s['expect']) {
                        throw new RuntimeException('batch_serial gave ' . json_encode($got) . ', expected ' . json_encode($s['expect']));
                    }
                    break;
                case 'check_fifo':
                    $book = new Fifo();
                    foreach ($s['steps'] as $a) {
                        $got = match ($a['act']) {
                            'receive' => $book->receive($a['layer'], $a['quantity'], $a['cost'], $a['date'] ?? ''),
                            'remove' => $book->remove($a['layer']),
                            'take' => $book->take($a['document'], $a['line'], $a['quantity'], $a['fallback']),
                            'release' => $book->release($a['document'], $a['line']),
                            'restore' => $book->restore($a['document'], $a['line'], $a['quantity']),
                            'left' => $book->left($a['layer']),
                        };
                        if (isset($a['expect']) && $got !== $a['expect']) {
                            throw new RuntimeException("fifo {$a['act']} gave " . json_encode($got) . ', expected ' . json_encode($a['expect']));
                        }
                    }
                    break;
                case 'check_oversold':
                    $book = new Fifo();
                    foreach ($s['steps'] as $a) {
                        $got = match ($a['act']) {
                            'receive' => $book->receive($a['layer'], $a['quantity'], $a['cost'], $a['date'] ?? ''),
                            'take' => $book->take($a['document'], $a['line'], $a['quantity'], $a['fallback']),
                            'status' => Oversold::status($book, $a['document'], $a['line']),
                            'cover' => Oversold::cover($book, $a['document'], $a['lines']),
                        };
                        if (isset($a['expect']) && $got !== $a['expect']) {
                            throw new RuntimeException("oversold {$a['act']} gave " . json_encode($got) . ', expected ' . json_encode($a['expect']));
                        }
                    }
                    break;
                case 'check_trace':
                    $book = new Fifo();
                    foreach ($s['fifo'] as $a) {
                        $a['act'] === 'receive' ? $book->receive($a['layer'], $a['quantity'], $a['cost'], $a['date'] ?? '') : $book->take($a['document'], $a['line'], $a['quantity'], $a['fallback']);
                    }
                    $got = Trace::sale($book, $s['document'], $s['lines'], $s['expenses'] ?? [], $s['entries'] ?? []);
                    if ($got !== $s['expect']) {
                        throw new RuntimeException('trace gave ' . json_encode($got) . ', expected ' . json_encode($s['expect']));
                    }
                    break;
                case 'cover_sale':
                case 'trace_sale':
                    $book = new Fifo();
                    foreach ($s['fifo'] as $a) {
                        $a['act'] === 'receive' ? $book->receive($a['layer'], $a['quantity'], $a['cost'], $a['date'] ?? '') : $book->take($a['document'], $a['line'], $a['quantity'], $a['fallback']);
                    }
                    if ($s['op'] === 'cover_sale') {
                        $got = Sale::cover($sc, $s['id'], $s['revision'], $s['document'], $book, $s['lines']);
                        foreach ($s['expect'] ?? [] as $k => $v) {
                            if ($got['cover'][$k] !== $v) {
                                throw new RuntimeException("cover $k: expected " . json_encode($v) . ', got ' . json_encode($got['cover'][$k]));
                            }
                        }
                        foreach ($s['result'] ?? [] as $k => $v) {
                            if (($got['result'][$k] ?? null) !== $v) {
                                throw new RuntimeException("cover result $k: expected $v, got " . json_encode($got['result']));
                            }
                        }
                    } else {
                        $got = Sale::trace($sc, 'sale', $s['id'], $book, $s['lines'], $s['expenses'] ?? []);
                        $sum = ['flags' => $got['flags'], 'cost' => $got['cost'], 'sources' => array_column($got['lines'], 'source'),
                            'entries' => array_map(fn ($e) => [$e['reversal'] ? 'reversal' : $e['status'], array_map(fn ($l) => $l['code'] . ':' . $l['debit'] . '/' . $l['credit'], $e['lines'])], $got['entries'])];
                        if ($sum !== $s['expect']) {
                            throw new RuntimeException('trace_sale gave ' . json_encode($sum) . ', expected ' . json_encode($s['expect']));
                        }
                    }
                    break;
                case 'round_trip_csv':
                    $files = $sc->exportCsv();
                    $copy = oab_test_ledger('b');
                    $rep = $copy->importCsv($files);
                    foreach (array_merge($rep['accounts'], $rep['journals']) as $k => $v) {
                        if ($v !== 'created') {
                            throw new RuntimeException("csv import of $k gave $v");
                        }
                    }
                    if ($copy->exportCsv() !== $files) {
                        throw new RuntimeException('the CSV files differ after a round trip');
                    }
                    if ($copy->export('XXX')['journals'] !== $sc->export('XXX')['journals'] || $copy->trialBalance() !== $sc->trialBalance()) {
                        throw new RuntimeException('the ledger differs after a CSV round trip');
                    }
                    $again = $copy->importCsv($files);
                    foreach (array_merge($again['accounts'], $again['journals']) as $k => $v) {
                        if ($v !== 'unchanged') {
                            throw new RuntimeException("second csv import of $k gave $v");
                        }
                    }
                    break;
                case 'check_csv_header':
                    foreach ($sc->exportCsv() as $name => $text) {
                        $first = explode("\r\n", $text)[0];
                        if ($first !== $s['files'][$name]) {
                            throw new RuntimeException("header of $name is $first");
                        }
                    }
                    break;
                case 'check_csv_rows':
                    foreach ($sc->exportCsv() as $name => $text) {
                        $rows = count(\OpenAccountingBlock\Reconciliation::parseCsv($text)) - 1;
                        if ($rows !== $s['counts'][$name]) {
                            throw new RuntimeException("$name has $rows rows, expected {$s['counts'][$name]}");
                        }
                    }
                    break;
                case 'import_csv':
                    $rep = $sc->importCsv($s['files']);
                    foreach (['accounts', 'journals'] as $part) {
                        foreach ($rep[$part] as $k => $v) {
                            if (isset($s['result'][$part]) && $v !== $s['result'][$part]) {
                                throw new RuntimeException("csv import of $k gave $v");
                            }
                        }
                    }
                    break;
                case 'check_text_export':
                    $have = explode("\n", $sc->exportText($s['currency']));
                    foreach ($s['contains'] as $want_line) {
                        if (!in_array($want_line, $have, true)) {
                            throw new RuntimeException('plain text lacks the line: ' . $want_line);
                        }
                    }
                    break;
                case 'approval_act':
                    $ap = $sc->approvals();
                    $act = $s['action'];
                    $got = match ($act) {
                        'propose' => $ap->propose($s['key'], $s['entry'], $s['at'] ?? null, $s['hours'] ?? Approvals::DEFAULT_HOURS),
                        'approve' => $ap->approve($resolve($s['id']), $s['by'], $s['at'] ?? null, $s['post'] ?? false),
                        'reject' => $ap->reject($resolve($s['id']), $s['by'], $s['at'] ?? null),
                        'execute' => $ap->execute($resolve($s['id'])),
                        'expire' => ['expired' => $ap->expire($s['at'] ?? null)],
                        default => throw new RuntimeException("unknown approval action $act"),
                    };
                    if (isset($s['save_as'])) {
                        $vars[$s['save_as']] = $got['id'];
                    }
                    foreach ($s['expect'] ?? [] as $k => $v) {
                        if (!array_key_exists($k, $got) || $got[$k] !== $v) {
                            throw new RuntimeException("$act: $k is " . json_encode($got[$k] ?? null) . ', expected ' . json_encode($v));
                        }
                    }
                    break;
                case 'check_approval':
                    $got = $sc->approvals()->get($resolve($s['id']));
                    foreach ($s['expect'] ?? [] as $k => $v) {
                        if (!array_key_exists($k, $got) || $got[$k] !== $v) {
                            throw new RuntimeException("approval $k is " . json_encode($got[$k] ?? null) . ', expected ' . json_encode($v));
                        }
                    }
                    foreach ($s['preview_has'] ?? [] as $needle) {
                        if (!str_contains($got['preview'], $needle)) {
                            throw new RuntimeException("preview lacks \"$needle\": {$got['preview']}");
                        }
                    }
                    if (isset($s['entry_status'])) {
                        $st = $got['entry_id'] === null ? null : $sc->journal($got['entry_id'])['status'];
                        if ($st !== $s['entry_status']) {
                            throw new RuntimeException('entry status is ' . json_encode($st));
                        }
                    }
                    if (isset($s['count'])) {
                        foreach ($s['count'] as $status => $n) {
                            if (count($sc->approvals()->all($status)) !== $n) {
                                throw new RuntimeException("count of $status differs");
                            }
                        }
                    }
                    break;
                case 'sync_act':
                    if (isset($s['add_company'])) {
                        $books($s['side'] ?? 'a', null)->addCompany($s['add_company']);
                    }
                    $side = $books($s['side'] ?? 'a', $s['company'] ?? null);
                    if (isset($s['account'])) {
                        $side->addAccount($s['account']);
                    }
                    if (isset($s['entry'])) {
                        $side->record($s['entry']);
                    }
                    break;
                case 'sync_run':
                    $from = $s['from'];
                    $to = $s['to'];
                    $src = $books($from, $s['company'] ?? null);
                    $dst = $books($to, $s['company'] ?? null);
                    if (isset($s['batch'])) {
                        $batch = $s['batch'];
                    } else {
                        $since = isset($s['since']) ? ($vars[$s['since']] ?? null) : null;
                        $ch = $src->sync()->changes($since, $to, $s['limit'] ?? null);
                        $batch = ['origin' => $from, 'accounts' => $ch['accounts'], 'journals' => $ch['journals']];
                        if (isset($s['save_cursor'])) {
                            $vars[$s['save_cursor']] = $ch['cursor'];
                        }
                    }
                    if (isset($s['only'])) {
                        $batch['journals'] = array_values(array_filter($batch['journals'], fn ($j) => in_array($j['key'], $s['only'], true)));
                    }
                    if (isset($s['reverse_order'])) {
                        $batch['journals'] = array_reverse($batch['journals']);
                    }
                    if (isset($s['sender_is_host'])) {
                        $batch['sender_is_host'] = $s['sender_is_host'];
                    }
                    $rep = $dst->sync()->apply($batch, $s['dry_run'] ?? false);
                    foreach ($s['result'] ?? [] as $k => $v) {
                        if (($rep['journals'][$k] ?? null) !== $v) {
                            throw new RuntimeException("entry $k gave " . json_encode($rep['journals'][$k] ?? null) . ", expected $v");
                        }
                    }
                    foreach ($s['accounts_result'] ?? [] as $k => $v) {
                        if (($rep['accounts'][$k] ?? null) !== $v) {
                            throw new RuntimeException("account $k gave " . json_encode($rep['accounts'][$k] ?? null) . ", expected $v");
                        }
                    }
                    if (isset($s['reported']) && count($rep['journals']) !== $s['reported']) {
                        throw new RuntimeException('reported ' . count($rep['journals']) . ' entries: ' . json_encode($rep['journals']));
                    }
                    if (isset($s['pending']) && $rep['pending'] !== $s['pending']) {
                        throw new RuntimeException('pending ' . json_encode($rep['pending']));
                    }
                    if (isset($s['resolved']) && $rep['resolved'] !== $s['resolved']) {
                        throw new RuntimeException('resolved ' . json_encode($rep['resolved']));
                    }
                    if (array_key_exists('stopped', $s) && $rep['stopped'] !== $s['stopped']) {
                        throw new RuntimeException('stopped at ' . json_encode($rep['stopped']));
                    }
                    break;
                case 'check_sync':
                    $a = $books('a', $s['company'] ?? null);
                    $b = $books('b', $s['company'] ?? null);
                    $keys = fn ($x) => array_map(fn ($j) => $j['key'], $x->export('XXX')['journals']);
                    foreach ($s['counts'] ?? [] as $side => $n) {
                        $have = count($keys($side === 'a' ? $a : $b));
                        if ($have !== $n) {
                            throw new RuntimeException("side $side holds $have entries, expected $n");
                        }
                    }
                    foreach ($s['pending'] ?? [] as $side => $n) {
                        $have = count(($side === 'a' ? $a : $b)->sync()->pending());
                        if ($have !== $n) {
                            throw new RuntimeException("side $side has $have pending, expected $n");
                        }
                    }
                    if (($s['same_entries'] ?? false) === true) {
                        $ka = $keys($a);
                        $kb = $keys($b);
                        sort($ka);
                        sort($kb);
                        if ($ka !== $kb || $a->trialBalance() !== $b->trialBalance()) {
                            throw new RuntimeException('the two sides differ: ' . json_encode([$ka, $kb]));
                        }
                    }
                    foreach ($s['origin'] ?? [] as $side => $map) {
                        foreach ($map as $key => $want_origin) {
                            $have = 'missing';
                            foreach (($side === 'a' ? $a : $b)->export('XXX')['journals'] as $j) {
                                if ($j['key'] === $key) {
                                    $have = $j['origin'] ?? null;
                                    break;
                                }
                            }
                            if ($have !== $want_origin) {
                                throw new RuntimeException("entry $key on side $side has origin " . json_encode($have));
                            }
                        }
                    }
                    break;
                default:
                    throw new RuntimeException('unknown op ' . $s['op']);
            }
            if ($want !== null) {
                throw new RuntimeException("$label: expected error $want, but it succeeded");
            }
        } catch (LedgerException $e) {
            if ($want !== $e->errorCode) {
                throw new RuntimeException("$label: " . ($want === null ? 'unexpected error ' : "expected $want, got ") . $e->errorCode . ' (' . $e->getMessage() . ')');
            }
        }
    }
    if (isset($c['expect']['trial_balance'])) {
        $tb($c['expect']['trial_balance'], $l);
    }
}

foreach ($files as $f) {
    $c = json_decode(file_get_contents($f), true, 512, JSON_THROW_ON_ERROR);
    if ($only !== '' && !str_contains($c['id'], $only)) {
        continue;
    }
    try {
        run_case($c);
        $pass++;
        echo "ok   {$c['id']}\n";
    } catch (Throwable $e) {
        $fail[] = $c['id'];
        echo "FAIL {$c['id']}: {$e->getMessage()}\n";
    }
}
echo "\nconformance: $pass passed, " . count($fail) . " failed\n";
exit($fail ? 1 : 0);
