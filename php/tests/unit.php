<?php
declare(strict_types=1);

// Unit tests for the parts the conformance cases do not reach: money, import conflicts, dry run, file storage.
require __DIR__ . '/bootstrap.php';

use OpenAccountingBlock\Cash;
use OpenAccountingBlock\Costing\BatchSerial;
use OpenAccountingBlock\Costing\Fifo;
use OpenAccountingBlock\Costing\PostedCost;
use OpenAccountingBlock\Costing\Oversold;
use OpenAccountingBlock\Costing\Trace;
use OpenAccountingBlock\Costing\MovingAverage;
use OpenAccountingBlock\Ledger;
use OpenAccountingBlock\Sync;
use OpenAccountingBlock\LedgerException;
use OpenAccountingBlock\Money;
use OpenAccountingBlock\Reports;
use OpenAccountingBlock\SaleProfit;
use OpenAccountingBlock\BusinessOverview;
use OpenAccountingBlock\YearClose;
use OpenAccountingBlock\Assets;
use OpenAccountingBlock\Repair;
use OpenAccountingBlock\Health;
use OpenAccountingBlock\HealthAdvice;
use OpenAccountingBlock\HealthNightly;
use OpenAccountingBlock\Sale;
use OpenAccountingBlock\Tax;

$n = 0;
$failed = 0;
function t(string $name, callable $f): void
{
    global $n, $failed;
    $n++;
    try {
        $f();
        echo "ok   $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL $name: {$e->getMessage()}\n";
    }
}
function eq(mixed $a, mixed $b, string $m = ''): void
{
    if ($a !== $b) {
        throw new RuntimeException(($m ? "$m: " : '') . 'expected ' . var_export($b, true) . ', got ' . var_export($a, true));
    }
}
function ok(bool $cond, string $m = ''): void
{
    eq($cond, true, $m);
}
function refuses(string $code, callable $f): void
{
    try {
        $f();
    } catch (LedgerException $e) {
        eq($e->errorCode, $code);
        return;
    }
    throw new RuntimeException("expected $code, but nothing was refused");
}

t('money: exact parse and format', function () {
    eq(Money::parse('1250.50'), 1250500000);
    eq(Money::parse('-0.000001'), -1);
    eq(Money::format(Money::parse('0.1') + Money::parse('0.2')), '0.30');
    eq(Money::format(Money::parse('1.123456')), '1.123456');
    eq(Money::format(Money::parse('1250.5')), '1250.50');
    eq(Money::format(Money::parse('9223372036854.775807')), '9223372036854.775807');
});
t('money: refuses floats, separators, exponents, too many places, overflow', function () {
    foreach ([12.5, '1,250.50', '1e3', '1.1234567', '', 'abc', '9223372036855.000000', '99999999999999999999'] as $bad) {
        refuses('bad_amount', fn () => Money::parse($bad));
    }
});
t('money: addition never wraps around', function () {
    refuses('bad_amount', fn () => Money::add(PHP_INT_MAX, 1));
});

function shop(): Ledger
{
    $l = new Ledger();
    $l->addAccount(['id' => 'cash', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset', 'role' => 'cash']);
    $l->addAccount(['id' => 'cap', 'code' => '3100', 'name' => 'Capital', 'type' => 'equity', 'role' => 'equity']);
    return $l;
}
function entry(string $key, string $amount, string $status = 'posted'): array
{
    return ['key' => $key, 'date' => '2026-01-02', 'status' => $status, 'lines' => [
        ['account' => 'cash', 'debit' => $amount, 'credit' => '0'], ['account' => 'cap', 'debit' => '0', 'credit' => $amount]]];
}

t('import: dry run changes nothing and reports what would happen', function () {
    $a = shop();
    $a->record(entry('manual:1:1', '100.00'));
    $doc = $a->export('IDR');
    $b = shop();
    $dry = $b->import($doc, true);
    eq($dry['journals']['manual:1:1'], 'created');
    eq(count($b->export('IDR')['journals']), 0);
    $real = $b->import($doc);
    eq($real['journals']['manual:1:1'], 'created');
    eq($b->trialBalance()['debit'], '100.00');
});
t('import: a posted entry that differs under the same key is a conflict and is not merged', function () {
    $a = shop();
    $a->record(entry('manual:1:1', '100.00'));
    $doc = $a->export('IDR');
    $b = shop();
    $b->record(entry('manual:1:1', '200.00'));
    $rep = $b->import($doc);
    eq($rep['journals']['manual:1:1'], 'rejected: key_conflict');
    eq($b->trialBalance()['debit'], '200.00');
});
t('import: a reversal that does not mirror its target is rejected', function () {
    $a = shop();
    $a->record(['id' => 'm1'] + entry('manual:1:1', '100.00'));
    $rid = $a->reverse('m1');
    $doc = $a->export('IDR');
    foreach ($doc['journals'] as &$j) {
        if (isset($j['reverses'])) {
            $j['lines'][0]['debit'] = '1.00';
            $j['lines'][1]['credit'] = '1.00';
        }
    }
    unset($j);
    $rep = shop()->import($doc);
    eq($rep['journals']['manual:1:1:reversal'], 'rejected: bad_reversal');
});
t('import: refuses a document of another format or version', function () {
    refuses('bad_document', fn () => shop()->import(['format' => 'x', 'version' => 1]));
    refuses('bad_document', fn () => shop()->import(['format' => 'open-accounting-block', 'version' => 2]));
});
t('import: a type change on an account that has postings is rejected', function () {
    $a = shop();
    $a->record(entry('manual:1:1', '100.00'));
    $doc = $a->export('IDR');
    foreach ($doc['accounts'] as &$ac) {
        if ($ac['id'] === 'cash') {
            $ac['type'] = 'expense';
            unset($ac['role']);
        }
    }
    unset($ac);
    $rep = $a->import($doc);
    eq($rep['accounts']['cash'], 'rejected: type_mismatch');
});
t('storage: a file database keeps the ledger between runs', function () {
    $f = sys_get_temp_dir() . '/oab-' . bin2hex(random_bytes(4)) . '.sqlite';
    $a = new Ledger('sqlite:' . $f);
    $a->addAccount(['id' => 'cash', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset']);
    $a->addAccount(['id' => 'cap', 'code' => '3100', 'name' => 'Capital', 'type' => 'equity']);
    $a->record(entry('manual:1:1', '100.00'));
    unset($a);
    $b = new Ledger('sqlite:' . $f);
    eq($b->trialBalance()['debit'], '100.00');
    eq($b->record(entry('manual:1:1', '100.00'))['result'], 'unchanged');
    unset($b);
    @unlink($f);
});
t('fixture: the worked example imports and gives the same trial balance as the JavaScript checker', function () {
    $doc = json_decode(file_get_contents(__DIR__ . '/../../spec/fixtures/minimal-shop.json'), true, 512, JSON_THROW_ON_ERROR);
    $l = new Ledger();
    $rep = $l->import($doc);
    foreach ($rep['journals'] as $k => $v) {
        eq($v, 'created', $k);
    }
    $tb = $l->trialBalance();
    eq($tb['balanced'], true);
    eq($tb['debit'], '30860000.00');
    $cash = array_values(array_filter($tb['rows'], fn ($r) => $r['code'] === '1010'))[0];
    eq($cash['balance'], '6220000.00');
    $out = $l->export('IDR');
    eq(count($out['journals']), 10);
    eq($out['accounts'][0]['code'], '1000');
});

t('fixture: the multi-company example round-trips as a whole and company by company', function () {
    $doc = json_decode(file_get_contents(__DIR__ . '/../../spec/fixtures/multi-company.json'), true, 512, JSON_THROW_ON_ERROR);
    $l = new Ledger();
    $l->setRate(['from' => 'USD', 'to' => 'IDR', 'kind' => 'closing', 'date' => '2026-01-31', 'rate' => '15000.50']);
    $doc['rates'] = [['from' => 'USD', 'to' => 'IDR', 'kind' => 'closing', 'date' => '2026-01-31', 'rate' => '15000.50']];
    $rep = $l->importAll($doc);
    eq($rep['companies'], ['co-a' => 'created', 'co-b' => 'created', 'default' => 'unchanged']);
    eq($rep['rates']['USD/IDR/closing/2026-01-31'], 'unchanged');
    eq($l->company('co-a')->trialBalance()['debit'], '600000.00');
    eq($l->company('co-b')->trialBalance()['debit'], '350000.00');
    eq($l->intercompanyCheck(['co-a', 'co-b']), []);
    $out = $l->exportAll('IDR', ['generator' => 'open-accounting-block/spec-fixture', 'note' => $doc['meta']['note']]);
    eq($out, $doc);
    // one company alone: a plain document, no company keys, imports into an empty ledger
    $one = $l->company('co-a')->export('IDR');
    eq(isset($one['companies']), false);
    eq(isset($one['accounts'][0]['company']), false);
    $solo = new Ledger();
    $solo->import($one);
    eq($solo->trialBalance()['debit'], '600000.00');
    // a dry run into a fresh ledger reports what would happen and writes nothing
    $old = new Ledger();
    $dry = $old->importAll($doc, true);
    eq(count($old->companies()), 1);
    eq($dry['companies']['co-b'], 'created');
    // a changed currency on a known company is refused, not applied
    $doc['companies'][0]['currency'] = 'USD';
    eq($l->importAll($doc)['companies']['co-a'], 'rejected: currency differs');
});

t('docs: the worked correction example in the API reference behaves as documented', function () {
    $ledger = new Ledger();
    $ledger->addAccount(['id' => 'a-1010', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset', 'role' => 'cash']);
    $ledger->addAccount(['id' => 'a-5200', 'code' => '5200', 'name' => 'Rent', 'type' => 'expense', 'role' => 'expense']);
    $ledger->record([
        'id' => 'm1', 'key' => 'manual:1:1', 'date' => '2026-01-20',
        'lines' => [
            ['account' => 'a-5200', 'debit' => '1500.00', 'credit' => '0'],
            ['account' => 'a-1010', 'debit' => '0', 'credit' => '1500.00'],
        ],
    ]);
    $newId = $ledger->amend('m1', [
        'date' => '2026-01-20',
        'lines' => [
            ['account' => 'a-5200', 'debit' => '1200.00', 'credit' => '0'],
            ['account' => 'a-1010', 'debit' => '0', 'credit' => '1200.00'],
        ],
    ], 'Wrong amount');
    refuses('already_reversed', fn () => $ledger->reverse('m1'));
    eq($ledger->journal($newId)['amend_reason'], 'Wrong amount');
    $tb = $ledger->trialBalance();
    $rent = array_values(array_filter($tb['rows'], fn ($r) => $r['code'] === '5200'))[0];
    eq($rent['balance'], '1200.00');
});

t('docs: chart import, pack and protected-account examples behave as documented', function () {
    $ledger = new Ledger();
    $first = $ledger->importChart(Ledger::dataFile('charts', 'starter'));
    eq(count($first), 16);
    eq(array_unique(array_values($ledger->importChart(Ledger::dataFile('charts', 'starter')))), ['unchanged']);
    $pack = $ledger->applyPack(Ledger::dataFile('packs', 'id'));
    eq($pack['1010'], 'applied');
    eq($ledger->taxCode('std-1010'), '1101');
    refuses('role_protected', fn () => $ledger->deleteAccount('std-1010'));
    refuses('role_protected', fn () => $ledger->changeType('std-1010', 'expense'));
    refuses('bad_pack', fn () => $ledger->applyPack([]));
    refuses('bad_chart', fn () => $ledger->importChart([]));
    refuses('bad_pack', fn () => Ledger::dataFile('packs', '../x'));
});

t('docs: posting modes, the switch and the baseline behave as documented', function () {
    $ledger = new Ledger();
    $ledger->setPostingMode('purchases', 'draft');
    eq($ledger->policyFor('sales', '2026-02-01'), 'posted');
    eq($ledger->policyFor('purchases', '2026-02-01'), 'draft');
    $ledger->setAutomation(true, '2026-03-01');
    eq($ledger->policyFor('sales', '2026-02-28'), 'skipped');
    eq($ledger->policyFor('sales', '2026-03-01'), 'posted');
    $ledger->setAutomation(false);
    eq($ledger->policyFor('sales', '2026-03-01'), 'skipped');
    refuses('unknown_kind', fn () => $ledger->setPostingMode('x', 'auto'));
    refuses('bad_mode', fn () => $ledger->setPostingMode('sales', 'x'));
});

t('companies: a database made before companies existed opens in place and keeps its data', function () {
    $file = sys_get_temp_dir() . '/oab-old-' . bin2hex(random_bytes(4)) . '.sqlite';
    $old = new PDO('sqlite:' . $file);
    $old->exec(<<<'SQL'
CREATE TABLE accounts (
  id TEXT PRIMARY KEY, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL, type TEXT NOT NULL,
  posting INTEGER NOT NULL, parent TEXT REFERENCES accounts(id), role TEXT UNIQUE,
  active INTEGER NOT NULL DEFAULT 1, tax_code TEXT, updated_at TEXT
);
CREATE TABLE journals (
  seq INTEGER PRIMARY KEY AUTOINCREMENT, id TEXT NOT NULL UNIQUE, key TEXT NOT NULL UNIQUE, date TEXT NOT NULL,
  status TEXT NOT NULL, memo TEXT, reference TEXT, source_kind TEXT, source_id TEXT, source_revision INTEGER,
  reverses TEXT REFERENCES journals(id), amends TEXT REFERENCES journals(id), amend_reason TEXT, origin TEXT,
  created_at TEXT, updated_at TEXT
);
CREATE TABLE lines (
  journal_id TEXT NOT NULL REFERENCES journals(id) ON DELETE CASCADE, n INTEGER NOT NULL,
  account TEXT NOT NULL REFERENCES accounts(id), debit INTEGER NOT NULL, credit INTEGER NOT NULL, memo TEXT,
  PRIMARY KEY (journal_id, n)
);
CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT);
INSERT INTO accounts VALUES ('a-cash','1010','Cash','asset',1,NULL,'cash',1,NULL,NULL);
INSERT INTO accounts VALUES ('a-rev','4010','Revenue','income',1,NULL,'revenue',1,NULL,NULL);
INSERT INTO journals (id,key,date,status,created_at,updated_at) VALUES ('j1','sale:1:1','2026-01-05','posted','x','x');
INSERT INTO lines VALUES ('j1',0,'a-cash',5000000,0,NULL),('j1',1,'a-rev',0,5000000,NULL);
INSERT INTO settings VALUES ('mode:sales','draft');
SQL);
    $old = null;
    $ledger = new Ledger('sqlite:' . $file);
    eq($ledger->trialBalance()['rows'][0]['balance'], '5.00');
    eq($ledger->accountByRole('cash')['id'], 'a-cash');
    eq($ledger->journalByKey('sale:1:1')['id'], 'j1');
    eq($ledger->policyFor('sales', '2026-02-01'), 'draft');
    $ledger->addCompany(['id' => 'co-b', 'name' => 'Company B']);
    $b = $ledger->company('co-b');
    $b->addAccount(['id' => 'b-cash', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset', 'role' => 'cash']);
    eq($b->trialBalance()['rows'], []);
    eq($ledger->trialBalance()['balanced'], true);
    $again = new Ledger('sqlite:' . $file);
    eq(count($again->companies()), 2);
    eq($again->accountByRole('cash')['id'], 'a-cash');
    unset($ledger, $again, $b);
    gc_collect_cycles();
    @unlink($file);
});

t('docs: companies keep separate books in one ledger', function () {
    $ledger = new Ledger();
    $ledger->addCompany(['id' => 'co-a', 'name' => 'Company A', 'currency' => 'IDR']);
    $a = $ledger->company('co-a');
    $a->addAccount(['id' => 'a-cash', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset']);
    $a->addAccount(['id' => 'a-rev', 'code' => '4010', 'name' => 'Sales', 'type' => 'income']);
    $a->record(['key' => 'sale:1:1', 'date' => '2026-02-01', 'lines' => [['account' => 'a-cash', 'debit' => '10.00', 'credit' => '0'], ['account' => 'a-rev', 'debit' => '0', 'credit' => '10.00']]]);
    eq($a->trialBalance()['debit'], '10.00');
    eq($ledger->trialBalance()['rows'], []);
    eq(count($ledger->companies()), 2);
    refuses('cross_company', fn () => $ledger->record(['key' => 'x:1:1', 'date' => '2026-02-01', 'lines' => [['account' => 'a-cash', 'debit' => '1.00', 'credit' => '0'], ['account' => 'a-rev', 'debit' => '0', 'credit' => '1.00']]]));
    refuses('unknown_company', fn () => $ledger->company('nope'));
    refuses('duplicate_company', fn () => $ledger->addCompany(['id' => 'co-a', 'name' => 'Again']));
    refuses('bad_company', fn () => $ledger->addCompany(['name' => 'No id']));
});

t('docs: group chart and mapping', function () {
    $ledger = new Ledger();
    $ledger->addCompany(['id' => 'co-a', 'name' => 'Company A', 'currency' => 'IDR']);
    $a = $ledger->company('co-a');
    $a->addAccount(['id' => 'a-cash', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset']);
    $a->addAccount(['id' => 'a-rev', 'code' => '4010', 'name' => 'Sales', 'type' => 'income']);
    $a->record(['key' => 'sale:1:1', 'date' => '2026-02-01', 'lines' => [['account' => 'a-cash', 'debit' => '10.00', 'credit' => '0'], ['account' => 'a-rev', 'debit' => '0', 'credit' => '10.00']]]);
    $ledger->addGroupAccount(['code' => 'G-1000', 'name' => 'Cash', 'type' => 'asset']);
    $ledger->mapAccount('group', 'co-a', 'a-cash', 'G-1000');
    refuses('map_type_mismatch', fn () => $ledger->mapAccount('group', 'co-a', 'a-rev', 'G-1000'));
    $rows = $ledger->unmapped('group', ['co-a']);
    eq(count($rows), 1);
    eq($rows[0]['code'], '4010');
    eq($rows[0]['balance'], '-10.00');
    eq($ledger->groupBalances('group', ['co-a'])['rows'][0]['balance'], '10.00');
});

t('docs: consolidated trial balance', function () {
    $ledger = new Ledger();
    foreach (['co-a', 'co-b'] as $id) {
        $ledger->addCompany(['id' => $id, 'name' => $id, 'currency' => 'IDR']);
        $b = $ledger->company($id);
        $b->addAccount(['id' => "$id-cash", 'code' => '1010', 'name' => 'Cash', 'type' => 'asset']);
        $b->addAccount(['id' => "$id-rev", 'code' => '4010', 'name' => 'Sales', 'type' => 'income']);
        $b->record(['key' => 'sale:1:1', 'date' => '2026-02-01', 'lines' => [['account' => "$id-cash", 'debit' => '10.00', 'credit' => '0'], ['account' => "$id-rev", 'debit' => '0', 'credit' => '10.00']]]);
    }
    $ledger->addGroupAccount(['code' => 'G-1000', 'name' => 'Cash', 'type' => 'asset']);
    $ledger->mapAccount('group', 'co-a', 'co-a-cash', 'G-1000');
    refuses('unmapped_balances', fn () => $ledger->consolidatedTrialBalance(['companies' => ['co-a', 'co-b']]));
    $r = $ledger->consolidatedTrialBalance(['companies' => ['co-a', 'co-b'], 'unmapped' => 'include', 'types' => ['asset'], 'drill' => true]);
    eq($r['rows'][0]['columns'], ['co-a' => '10.00', 'co-b' => '0.00']);
    eq($r['rows'][0]['total'], '10.00');
    eq(count($r['rows'][0]['drill']), 1);
    refuses('bad_option', fn () => $ledger->consolidatedTrialBalance(['companies' => ['co-a'], 'unmapped' => 'maybe']));
});

t('docs: document layer', function () {
    $ledger = new Ledger();
    $ledger->addAccount(['id' => 'cash', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset']);
    $ledger->addAccount(['id' => 'rev', 'code' => '4010', 'name' => 'Sales', 'type' => 'income']);
    $entry = fn (string $date, string $amount) => ['date' => $date, 'lines' => [['account' => 'cash', 'debit' => $amount, 'credit' => '0'], ['account' => 'rev', 'debit' => '0', 'credit' => $amount]]];
    $docs = $ledger->documents();
    eq($docs->sync('sales', '1', 1, [$entry('2026-01-05', '100.00')])['created'], 1);
    $r = $docs->sync('sales', '1', 2, [$entry('2026-02-03', '120.00')]);
    eq($r['reposted'], 1);
    eq($ledger->trialBalance('2026-01-31')['rows'][0]['balance'], '0.00');
    eq($ledger->trialBalance()['rows'][0]['balance'], '120.00');
    eq($docs->sync('sales', '1', 2, [$entry('2026-02-03', '120.00')])['unchanged'], 1);
    eq($docs->delete('sales', '1')['reversed'], 1);
    eq($ledger->trialBalance()['rows'][0]['balance'], '0.00');
    eq($ledger->journalByKey('sales:1:1:g2') !== null, true);
    refuses('not_draft', fn () => $ledger->discardDraft($ledger->journalByKey('sales:1:1')['id']));
});

t('docs: intercompany link and elimination', function () {
    $ledger = new Ledger();
    foreach (['co-a', 'co-b'] as $id) {
        $ledger->addCompany(['id' => $id, 'name' => $id, 'currency' => 'IDR']);
        $b = $ledger->company($id);
        $b->addAccount(['id' => "$id-cash", 'code' => '1010', 'name' => 'Cash', 'type' => 'asset']);
        $b->addAccount(['id' => "$id-icr", 'code' => '1500', 'name' => 'Due from group', 'type' => 'asset', 'role' => 'ic_receivable']);
        $b->addAccount(['id' => "$id-icp", 'code' => '2500', 'name' => 'Due to group', 'type' => 'liability', 'role' => 'ic_payable']);
    }
    refuses('type_mismatch', fn () => $ledger->company('co-a')->setRole('co-a-cash', 'ic_payable'));
    refuses('bad_option', fn () => $ledger->company('co-a')->record(['key' => 'x', 'date' => '2026-01-01', 'link' => '', 'lines' => []]));
    $a = $ledger->company('co-a');
    $loan = $a->record(['key' => 'loan', 'date' => '2026-01-10', 'link' => 'L1', 'lines' => [['account' => 'co-a-icr', 'debit' => '100.00', 'credit' => '0'], ['account' => 'co-a-cash', 'debit' => '0', 'credit' => '100.00']]]);
    eq($ledger->intercompanyCheck(['co-a', 'co-b'])[0]['status'], 'one_sided');
    $ledger->company('co-b')->record(['key' => 'loan', 'date' => '2026-01-10', 'link' => 'L1', 'lines' => [['account' => 'co-b-cash', 'debit' => '100.00', 'credit' => '0'], ['account' => 'co-b-icp', 'debit' => '0', 'credit' => '100.00']]]);
    eq($ledger->intercompanyCheck(['co-a', 'co-b']), []);
    // a reversal keeps the link, so the link nets to zero on that side and the sides now disagree
    $rev = $a->reverse($loan['id']);
    eq($a->journal($rev)['link'], 'L1');
    eq($ledger->intercompanyCheck(['co-a', 'co-b'])[0]['status'], 'mismatch');
});

t('docs: rates and translation', function () {
    $ledger = new Ledger();
    $ledger->setRate(['from' => 'USD', 'to' => 'IDR', 'kind' => 'closing', 'date' => '2026-01-31', 'rate' => '15000']);
    $ledger->setRate(['from' => 'USD', 'to' => 'IDR', 'kind' => 'closing', 'date' => '2026-01-31', 'rate' => '15100.5']);
    eq($ledger->rates(), [['from' => 'USD', 'to' => 'IDR', 'kind' => 'closing', 'date' => '2026-01-31', 'rate' => '15100.50']]);
    refuses('bad_option', fn () => $ledger->setRate(['from' => 'USD', 'to' => 'IDR', 'kind' => 'closing', 'date' => '2026-01-31', 'rate' => '0']));
    refuses('bad_date', fn () => $ledger->setRate(['from' => 'USD', 'to' => 'IDR', 'kind' => 'closing', 'date' => 'soon', 'rate' => '1']));
    eq(\OpenAccountingBlock\Rates::convert(1, 500000), 1);
    eq(\OpenAccountingBlock\Rates::convert(-1, 500000), -1);
    eq(\OpenAccountingBlock\Rates::convert(1, 499999), 0);
    eq(\OpenAccountingBlock\Rates::convert(2_000_000, 15_000_000_000), 30_000_000_000);
    $ledger->addCompany(['id' => 'co-b', 'name' => 'B', 'currency' => 'USD']);
    refuses('bad_date', fn () => $ledger->consolidatedTrialBalance(['companies' => ['co-b'], 'group_currency' => 'IDR']));
});

t('docs: use case, two companies and one consolidated trial balance', function () {
    $ledger = new Ledger();
    $ledger->addCompany(['id' => 'shop', 'name' => 'Alpha Shop', 'currency' => 'IDR']);
    $ledger->addCompany(['id' => 'svc', 'name' => 'Beta Services', 'currency' => 'IDR']);
    $shop = $ledger->company('shop');
    $svc = $ledger->company('svc');
    // Different charts: the shop has a till, the service company a bank account.
    $shop->addAccount(['id' => 's-cash', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset', 'role' => 'cash']);
    $shop->addAccount(['id' => 's-icr', 'code' => '1500', 'name' => 'Due from Beta', 'type' => 'asset', 'role' => 'ic_receivable']);
    $shop->addAccount(['id' => 's-rev', 'code' => '4010', 'name' => 'Sales', 'type' => 'income']);
    $svc->addAccount(['id' => 'v-bank', 'code' => '1100', 'name' => 'Bank', 'type' => 'asset', 'role' => 'cash']);
    $svc->addAccount(['id' => 'v-icp', 'code' => '2500', 'name' => 'Due to Alpha', 'type' => 'liability', 'role' => 'ic_payable']);
    $svc->addAccount(['id' => 'v-fee', 'code' => '5010', 'name' => 'Fees', 'type' => 'expense']);
    $line = fn (string $a, string $d, string $c) => ['account' => $a, 'debit' => $d, 'credit' => $c];
    // The shop sells for cash, then lends 300.00 to the service company.
    $shop->record(['key' => 'sale:1:1', 'date' => '2026-03-01', 'lines' => [$line('s-cash', '1000.00', '0'), $line('s-rev', '0', '1000.00')]]);
    $shop->record(['key' => 'loan:1', 'date' => '2026-03-05', 'link' => 'IC-1', 'lines' => [$line('s-icr', '300.00', '0'), $line('s-cash', '0', '300.00')]]);
    $svc->record(['key' => 'loan:1', 'date' => '2026-03-05', 'link' => 'IC-1', 'lines' => [$line('v-bank', '300.00', '0'), $line('v-icp', '0', '300.00')]]);
    $svc->record(['key' => 'fee:1', 'date' => '2026-03-07', 'lines' => [$line('v-fee', '50.00', '0'), $line('v-bank', '0', '50.00')]]);
    foreach ([['G-1000', 'Cash and bank', 'asset'], ['G-1500', 'Due between companies (asset)', 'asset'], ['G-2500', 'Due between companies (liability)', 'liability'], ['G-4000', 'Revenue', 'income'], ['G-5000', 'Costs', 'expense']] as [$code, $name, $type]) {
        $ledger->addGroupAccount(['code' => $code, 'name' => $name, 'type' => $type]);
    }
    foreach ([['shop', 's-cash', 'G-1000'], ['svc', 'v-bank', 'G-1000'], ['shop', 's-icr', 'G-1500'], ['svc', 'v-icp', 'G-2500'], ['shop', 's-rev', 'G-4000'], ['svc', 'v-fee', 'G-5000']] as [$c, $a, $g]) {
        $ledger->mapAccount('group', $c, $a, $g);
    }
    eq($ledger->unmapped('group', ['shop', 'svc']), []);
    eq($ledger->intercompanyCheck(['shop', 'svc']), []);
    $opts = ['companies' => ['shop', 'svc'], 'as_of' => '2026-03-31'];
    $plain = $ledger->consolidatedTrialBalance($opts);
    $by = fn (array $r) => array_column($r['rows'], null, 'code');
    $p = $by($plain);
    eq($p['G-1000']['columns'], ['shop' => '700.00', 'svc' => '250.00']);
    eq($p['G-1000']['total'], '950.00');
    eq($p['G-1500']['total'], '300.00');
    eq($p['G-2500']['total'], '-300.00');
    $elim = $by($ledger->consolidatedTrialBalance($opts + ['eliminate_intercompany' => true]));
    eq(isset($elim['G-1500']) || isset($elim['G-2500']), false);
    eq($elim['G-1000']['total'], '950.00');
    eq($elim['G-4000']['total'], '-1000.00');
    eq($elim['G-5000']['total'], '50.00');
});

t('docs: the sale adapter reproduces the worked example and feeds the document layer', function () {
    $doc = json_decode(file_get_contents(__DIR__ . '/../../spec/fixtures/minimal-shop.json'), true, 512, JSON_THROW_ON_ERROR);
    $ledger = new Ledger();
    foreach ($doc['accounts'] as $a) {
        $ledger->addAccount($a);
    }
    $entries = \OpenAccountingBlock\Sale::entries($ledger, ['date' => '2026-01-10', 'total' => '2220000.00', 'tax' => '200000.00', 'shipping' => '20000.00']);
    eq(count($entries), 2);
    $shape = fn (array $lines) => array_map(fn ($l) => [$l['account'], $l['debit'], $l['credit']], $lines);
    $byKey = [];
    foreach ($doc['journals'] as $j) {
        $byKey[$j['key']] = $shape($j['lines']);
    }
    eq($shape($entries[0]['lines']), $byKey['sale:1:1']);
    eq($shape($entries[1]['lines']), $byKey['sale_tax:1:1']);
    $docs = $ledger->documents();
    eq($docs->sync('sales', '1', 1, $entries)['created'], 2);
    eq($docs->sync('sales', '1', 1, $entries)['unchanged'], 2);
    $tb = array_column($ledger->trialBalance()['rows'], 'balance', 'code');
    eq($tb['4010'], '-2000000.00');
    $ledger->addAccount(['id' => 'a-4015', 'code' => '4015', 'name' => 'Sales Returns', 'type' => 'income', 'role' => 'returns']);
    $ret = \OpenAccountingBlock\Sale::returnEntries($ledger, ['date' => '2026-01-20', 'total' => '1110000.00', 'tax' => '100000.00', 'shipping' => '10000.00']);
    eq($docs->sync('sale_returns', '1', 1, $ret)['created'], 2);
    $tb = array_column($ledger->trialBalance()['rows'], 'balance', 'code');
    eq($tb['2200'], '-100000.00');
    eq($tb['4020'], '-10000.00');
    eq($ledger->trialBalance()['balanced'], true);
    refuses('role_missing', fn () => \OpenAccountingBlock\Sale::entries(new Ledger(), ['date' => '2026-01-10', 'total' => '1.00']));
});

t('sale cost: the three-entry sale of the worked example, then a return and a delete', function () {
    $ledger = new Ledger();
    foreach ([['ar', '1100', 'asset', 'receivable'], ['inv', '1200', 'asset', 'inventory'], ['tax', '2200', 'liability', 'tax_payable'], ['rev', '4010', 'income', 'revenue'], ['ret', '4015', 'income', 'returns'], ['ship', '4020', 'income', 'shipping'], ['cogs', '5100', 'expense', 'cogs']] as [$id, $code, $type, $role]) {
        $ledger->addAccount(['id' => $id, 'code' => $code, 'name' => $id, 'type' => $type, 'role' => $role]);
    }
    $sale = ['date' => '2026-01-10', 'total' => '2220000.00', 'tax' => '200000.00', 'shipping' => '20000.00', 'status' => 'completed', 'cost' => '1200000.00'];
    $docs = $ledger->documents();
    eq($docs->sync('sales', '1', 1, \OpenAccountingBlock\Sale::entries($ledger, $sale))['created'], 3);
    $tb = array_column($ledger->trialBalance()['rows'], 'balance', 'code');
    eq($tb['5100'], '1200000.00');
    eq($tb['1200'], '-1200000.00');
    $ret = ['date' => '2026-01-20', 'total' => '555000.00', 'tax' => '50000.00', 'status' => 'received', 'cost' => '600000.00'];
    eq($docs->sync('sale_returns', '1', 1, \OpenAccountingBlock\Sale::returnEntries($ledger, $ret))['created'], 3);
    $tb = array_column($ledger->trialBalance()['rows'], 'balance', 'code');
    eq($tb['5100'], '600000.00');
    eq($tb['1200'], '-600000.00');
    $docs->delete('sales', '1');
    $docs->delete('sale_returns', '1');
    foreach (array_column($ledger->trialBalance()['rows'], 'balance') as $b) {
        eq($b, '0.00');
    }
    refuses('bad_amount', fn () => \OpenAccountingBlock\Sale::entries($ledger, ['date' => '2026-01-10', 'total' => '1.00', 'cost' => '-1']));
});

t('purchase: received posts, ordered does not, a return credits inventory', function () {
    $ledger = new Ledger();
    $ledger->addAccount(['id' => 'inv', 'code' => '1200', 'name' => 'Inventory', 'type' => 'asset', 'role' => 'inventory']);
    $ledger->addAccount(['id' => 'ap', 'code' => '2100', 'name' => 'Payable', 'type' => 'liability', 'role' => 'payable']);
    $p = ['date' => '2026-02-01', 'total' => '1110000.00', 'tax' => '110000.00', 'status' => 'received'];
    $docs = $ledger->documents();
    eq(\OpenAccountingBlock\Purchase::entries($ledger, ['status' => 'ordered'] + $p), []);
    eq($docs->sync('purchases', '1', 1, \OpenAccountingBlock\Purchase::entries($ledger, $p))['created'], 1);
    eq($docs->sync('purchases', '1', 2, \OpenAccountingBlock\Purchase::entries($ledger, ['status' => 'ordered'] + $p))['reversed'], 1);
    eq($docs->sync('purchases', '1', 3, \OpenAccountingBlock\Purchase::entries($ledger, $p))['created'], 1);
    $r = ['date' => '2026-02-05', 'total' => '222000.00', 'status' => 'completed'];
    eq($docs->sync('purchase_returns', '1', 1, \OpenAccountingBlock\Purchase::returnEntries($ledger, $r))['created'], 1);
    $tb = array_column($ledger->trialBalance()['rows'], 'balance', 'code');
    eq($tb['1200'], '888000.00');
    eq($tb['2100'], '-888000.00');
    refuses('role_missing', fn () => \OpenAccountingBlock\Purchase::entries(new Ledger(), $p));
});

t('payment: four kinds, split parts, edit and delete', function () {
    $ledger = new Ledger();
    $ledger->addAccount(['id' => 'ar', 'code' => '1100', 'name' => 'Receivable', 'type' => 'asset', 'role' => 'receivable']);
    $ledger->addAccount(['id' => 'ap', 'code' => '2100', 'name' => 'Payable', 'type' => 'liability', 'role' => 'payable']);
    $ledger->addAccount(['id' => 'cash', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset']);
    $ledger->addAccount(['id' => 'card', 'code' => '1030', 'name' => 'Card', 'type' => 'asset']);
    $docs = $ledger->documents();
    $pay = fn (string $kind, array $p) => \OpenAccountingBlock\Payment::entries($ledger, $kind, $p);
    $split = ['date' => '2026-03-01', 'parts' => [['account' => 'cash', 'amount' => '100.00'], ['account' => 'card', 'amount' => '250.50']]];
    eq($docs->sync(\OpenAccountingBlock\Payment::documentKind('sale'), '1', 1, $pay('sale', $split))['created'], 1);
    $tb = array_column($ledger->trialBalance()['rows'], 'balance', 'code');
    eq($tb['1100'], '-350.50');
    eq($tb['1030'], '250.50');
    $one = ['date' => '2026-03-02', 'amount' => '30.00', 'account' => 'cash'];
    eq($docs->sync(\OpenAccountingBlock\Payment::documentKind('purchase'), '1', 1, $pay('purchase', $one))['created'], 1);
    eq($docs->sync(\OpenAccountingBlock\Payment::documentKind('purchase'), '1', 2, $pay('purchase', ['amount' => '31.00'] + $one))['reposted'], 1);
    $docs->delete('payments', '1');
    $docs->delete('purchase_payments', '1');
    $tb = array_column($ledger->trialBalance()['rows'], 'balance', 'code');
    eq($tb['1010'], '0.00');
    eq($tb['2100'], '0.00');
    eq($pay('sale_return', ['amount' => '0'] + $one), []);
    refuses('bad_document', fn () => $pay('sale', ['amount' => '1.00', 'date' => '2026-03-01']));
    refuses('bad_document', fn () => $pay('refund', $one));
});

t('cash: expense, opening once, transfer difference', function () {
    $l = new Ledger();
    foreach ([['bank', '1020', 'asset', null], ['cash', '1010', 'asset', null], ['rent', '6100', 'expense', null], ['exp', '6900', 'expense', 'expense'], ['eq', '3000', 'equity', 'equity'], ['loss', '6950', 'expense', 'transfer_loss']] as [$i, $c, $ty, $r]) {
        $l->addAccount(['id' => $i, 'code' => $c, 'name' => $i, 'type' => $ty, 'role' => $r]);
    }
    $docs = $l->documents();
    $open = ['date' => '2026-04-01', 'amount' => '100.00', 'account' => 'bank'];
    eq($docs->sync(Cash::documentKind('opening'), Cash::documentId('opening', $open, 'a'), 1, Cash::entries($l, 'opening', $open))['created'], 1);
    eq($docs->sync(Cash::documentKind('opening'), Cash::documentId('opening', $open, 'b'), 1, Cash::entries($l, 'opening', $open))['unchanged'], 1);
    $ex = ['date' => '2026-04-02', 'amount' => '40.00', 'account' => 'bank', 'category' => 'rent'];
    eq($docs->sync('expenses', '1', 1, Cash::entries($l, 'expense', $ex))['created'], 1);
    $tr = ['date' => '2026-04-03', 'amount' => '10.00', 'difference' => '-0.50', 'from' => 'bank', 'to' => 'cash'];
    eq($docs->sync('transfers', '1', 1, Cash::entries($l, 'transfer', $tr))['created'], 1);
    $tb = array_column($l->trialBalance()['rows'], 'balance', 'code');
    eq([$tb['1020'], $tb['1010'], $tb['6100'], $tb['6950'], $tb['3000']], ['50.00', '9.50', '40.00', '0.50', '-100.00']);
    refuses('bad_amount', fn () => Cash::entries($l, 'expense', ['amount' => '-1'] + $ex));
});

t('costing: moving average, landed cost, edit of a receipt', function () {
    // 10 on hand at 6000, 10 received at 8000 -> 7000
    eq(MovingAverage::receive('10', '6000', '10', '8000'), '7000.0000');
    // 10 units at 6000 and 20000 shipping: the purchase puts 8000 a unit into stock
    $landed = MovingAverage::landed('6000', '60000', '10', '80000', ['60000']);
    eq($landed, '8000.0000');
    eq(MovingAverage::receive('10', '6000', '10', $landed), '7000.0000');
    // the receipt is edited from 8000 to 9000 while all its units are still in stock
    eq(MovingAverage::revise('20', '7000', [['quantity' => '10', 'price' => '8000']], [['quantity' => '10', 'price' => '9000']]), '7500.0000');
    // big amounts do not wrap around
    eq(MovingAverage::landed('1', '9000000000', '3', '9000000000', ['9000000000']), '3000000000.0000');
    refuses('bad_amount', fn () => MovingAverage::receive('1', '1', 'x', '1'));
});

t('costing: FIFO layers, cost method setting', function () {
    $f = new Fifo();
    $f->receive('a', '10', '6000');
    $f->receive('b', '10', '8000');
    eq($f->take('s1', '1', '15', '0'), ['cost' => '100000.0000', 'covered' => '15.000000', 'short' => '0.000000']);
    eq($f->restore('s1', '1', '6'), ['cost' => '46000.0000', 'restored' => '6.000000']);
    $f->release('s1', '1');
    eq([$f->left('a'), $f->left('b')], ['10.000000', '10.000000']);
    $l = new Ledger();
    eq($l->costMethod(), 'average');
    $l->setCostMethod('fifo');
    eq($l->costMethod(), 'fifo');
    refuses('bad_mode', fn () => $l->setCostMethod('lifo'));
    refuses('bad_amount', fn () => (new Fifo())->receive('a', '-1', '1'));
});

t('costing: batch and serial items', function () {
    // 3 from a batch at 100, 2 from a batch at 200: 700, not 5 x the product cost of 150
    eq(BatchSerial::price('5', '150', [['qty' => '3', 'cost' => '100'], ['qty' => '2', 'cost' => '200']], []), ['cost' => '700.0000', 'covered' => '5.000000', 'rest' => '0.000000']);
    // a serial at 90 and 1 unit left at the product cost
    eq(BatchSerial::price('2', '150', [], [['id' => 'S1', 'cost' => '90']])['cost'], '240.0000');
    // a return whose serials do not match its quantity keeps the product cost
    eq(BatchSerial::price('3', '150', [], [['id' => 'S1', 'cost' => '90']], true, true)['cost'], '450.0000');
    refuses('bad_amount', fn () => BatchSerial::price('1', '-1', [], []));
});

t('costing: posted-cost snapshot and recalculate', function () {
    $r = PostedCost::recalculate(['a' => '50.00', 'b' => '0'], ['a' => '70.00', 'b' => '120.00']);
    eq([$r['lines'], $r['total'], $r['filled']], [['a' => '50.00', 'b' => '120.00'], '170.00', ['b']]);
    eq(PostedCost::recalculate($r['lines'], ['a' => '90.00', 'b' => '200.00'])['changed'], false);
    refuses('bad_amount', fn () => PostedCost::recalculate(['a' => '-1'], ['a' => '1']));
});

t('costing: oversold flag, cover and cost trace', function () {
    $book = new Fifo();
    $book->receive('a', '5', '6000');
    $took = $book->take('s1', '1', '8', '7000');
    eq([$took['cost'], $took['short'], Oversold::status($book, 's1', '1')], ['51000.0000', '3.000000', 'oversold']);
    $book->receive('b', '10', '8000');
    $c = Oversold::cover($book, 's1', ['1' => ['quantity' => '8', 'fallback' => '7000']]);
    eq([$c['total'], $c['covered'], $c['still']], ['54000.00', ['1'], []]);
    eq(Oversold::cover($book, 's1', ['1' => ['quantity' => '8', 'fallback' => '7000']])['changed'], false);
    $tr = Trace::sale($book, 's1', [['line' => '1', 'product' => 'Widget', 'quantity' => '8', 'fallback' => '7000']], [], []);
    eq([$tr['lines'][0]['source'], $tr['cost'], $tr['flags']], ['layers', '54000.00', ['not_in_books']]);
    refuses('bad_amount', fn () => Oversold::cover($book, 's1', ['1' => ['quantity' => '8']]));
});

t('tax: summary equals tax payable, and the filing report', function () {
    $l = new Ledger();
    foreach ([['ar', '1100', 'asset', 'receivable', null], ['tax', '2200', 'liability', 'tax_payable', '2191'], ['rev', '4010', 'income', 'revenue', '4021'], ['ret', '4015', 'income', 'returns', '4021'], ['ship', '4020', 'income', 'shipping', null]] as [$id, $code, $type, $role, $tc]) {
        $l->addAccount(['id' => $id, 'code' => $code, 'name' => $id, 'type' => $type, 'role' => $role, 'tax_code' => $tc]);
    }
    $sale = ['id' => 's1', 'kind' => 'sale', 'status' => 'completed', 'date' => '2026-11-20', 'total' => '22200', 'lines' => [['price' => '10000', 'quantity' => '2', 'rate' => '11']]];
    eq(Money::format(Tax::lineTax($sale['lines'][0])), '2200.00');
    $posted = ['date' => '2026-11-20', 'total' => '22200', 'tax' => Money::format(Tax::documentTax($sale))];
    $l->documents()->sync('sales', 's1', 1, Sale::entries($l, $posted));
    eq(Tax::summary([$sale])['output_tax'], '2200.00');
    eq($l->trialBalance()['rows'][1]['balance'], '-2200.00');
    $f = Tax::filing($l, null, null, [['code' => 'T1', 'label' => 'Sales less tax', 'plus' => ['4021'], 'minus' => ['2191']]]);
    eq([$f['codes'], $f['formulas']], [['2191' => '2200.00', '4021' => '20000.00'], ['T1' => '17800.00']]);
    refuses('bad_option', fn () => Tax::filing($l, null, null, [['code' => 'X', 'plus' => ['9999']]]));
    refuses('bad_document', fn () => Tax::summary([['kind' => 'gift']]));
});

t('reports: profit and loss, balance sheet, text', function () {
    $l = new Ledger();
    foreach ([['cash', '1010', 'asset'], ['cap', '3010', 'equity'], ['re', '3200', 'equity'], ['rev', '4010', 'income'], ['rent', '5010', 'expense']] as [$id, $code, $type]) {
        $l->addAccount(['id' => $id, 'code' => $code, 'name' => ucfirst($id), 'type' => $type]);
    }
    $rec = fn (string $k, string $d, array $lines, array $x = []) => $l->record(['key' => $k, 'date' => $d, 'lines' => array_map(fn ($a) => ['account' => $a[0], 'debit' => $a[1], 'credit' => $a[2]], $lines)] + $x);
    $rec('cap', '2026-01-01', [['cash', '10000', '0'], ['cap', '0', '10000']]);
    $rec('s', '2026-03-10', [['cash', '3000', '0'], ['rev', '0', '3000']]);
    $rec('r', '2026-03-15', [['rent', '800', '0'], ['cash', '0', '800']]);
    $pl = Reports::profitAndLoss($l, '2026-01-01', '2026-03-31');
    eq([$pl['income'], $pl['expense'], $pl['net_profit']], [['4010' => '3000.00'], ['5010' => '800.00'], '2200.00']);
    $bs = Reports::balanceSheet($l, '2026-03-31');
    eq([$bs['assets'], $bs['equity'], $bs['current_year_profit'], $bs['balanced']], [['1010' => '12200.00'], ['3010' => '10000.00', '3200' => '0.00'], '2200.00', true]);
    eq(str_contains(Reports::text($pl), 'Net profit') && str_contains(Reports::text($bs), 'Total equity'), true);
    eq(str_contains(Reports::text($bs), '12200.00'), true);
    refuses('bad_option', fn () => Reports::profitAndLoss($l, '2026-04-01', '2026-03-01'));
    eq(count($l->trialBalance(null, true)['rows']), 5);
});

t('consolidated reports: profit and loss and balance sheet per company', function () {
    $l = new Ledger();
    $l->addGroupAccount(['code' => 'G1010', 'name' => 'Cash', 'type' => 'asset']);
    $l->addGroupAccount(['code' => 'G4010', 'name' => 'Sales', 'type' => 'income']);
    foreach (['co-a', 'co-b'] as $c) {
        $l->addCompany(['id' => $c, 'name' => $c, 'currency' => 'IDR']);
        $b = $l->company($c);
        foreach ([['cash', '1010', 'asset'], ['rev', '4010', 'income']] as [$id, $code, $type]) {
            $b->addAccount(['id' => "$c-$id", 'code' => $code, 'name' => $code, 'type' => $type]);
            $l->mapAccount('group', $c, "$c-$id", "G$code");
        }
    }
    foreach (['co-a' => '100.00', 'co-b' => '30.50'] as $c => $amt) {
        $l->company($c)->record(['key' => 's', 'date' => '2026-01-05', 'lines' => [['account' => "$c-cash", 'debit' => $amt, 'credit' => '0'], ['account' => "$c-rev", 'debit' => '0', 'credit' => $amt]]]);
    }
    $o = ['companies' => ['co-a', 'co-b']];
    $pl = Reports::consolidatedProfitAndLoss($l, $o + ['from' => '2026-01-01', 'to' => '2026-01-31']);
    eq([$pl['income'][0]['code'], $pl['income'][0]['columns'], $pl['net_profit']['total']], ['G4010', ['co-a' => '100.00', 'co-b' => '30.50'], '130.50']);
    $bs = Reports::consolidatedBalanceSheet($l, $o + ['as_of' => '2026-01-31']);
    eq([$bs['total_assets']['total'], $bs['current_year_profit']['total'], $bs['total_equity']['total'], $bs['balanced']], ['130.50', '130.50', '130.50', true]);
    refuses('bad_option', fn () => Reports::consolidatedProfitAndLoss($l, $o + ['from' => '2026-02-01', 'to' => '2026-01-01']));
});

t('profit per sale and business overview: the worked examples', function () {
    $l = new Ledger();
    foreach ([['ar', '1100', 'asset', 'receivable'], ['cash', '1010', 'asset', 'cash'], ['inv', '1200', 'asset', 'inventory'], ['tax', '2200', 'liability', 'tax_payable'],
        ['rev', '4010', 'income', 'revenue'], ['ret', '4015', 'income', 'returns'], ['ship', '4020', 'income', 'shipping'], ['cogs', '5100', 'expense', 'cogs'], ['rent', '6010', 'expense', 'expense']] as [$id, $code, $type, $role]) {
        $l->addAccount(['id' => $id, 'code' => $code, 'name' => $code, 'type' => $type, 'role' => $role]);
    }
    $d = $l->documents();
    $d->sync('sales', '1', 1, Sale::entries($l, ['date' => '2026-01-10', 'total' => '1000.00', 'status' => 'completed', 'cost' => '600.00']));
    $d->sync('sale_returns', 'r1', 1, Sale::returnEntries($l, ['date' => '2026-02-05', 'total' => '100.00', 'status' => 'received', 'cost' => '60.00']));
    $d->sync('expenses', 'e1', 1, Cash::entries($l, 'expense', ['date' => '2026-01-12', 'amount' => '20.00', 'account' => 'cash', 'category' => 'rent']));
    $p = SaleProfit::figures($l, '1', ['returns' => ['r1'], 'expenses' => ['e1'], 'commission' => '10.00']);
    eq([$p['sales'], $p['cost_of_goods'], $p['gross_profit'], $p['linked_costs'], $p['net_profit'], $p['margin'], $p['in_books']], ['900.00', '540.00', '360.00', '20.00', '330.00', '36.7', true]);
    $pl = Reports::profitAndLoss($l, '2026-01-01', '2026-02-28');
    eq($pl['net_profit'], '340.00'); // the books hold no commission: 330.00 + 10.00
    $o = BusinessOverview::overview($l, ['from' => '2026-02-01', 'to' => '2026-02-28']);
    eq([$o['current']['income'], $o['current']['net_profit'], $o['previous_from'], $o['previous']['net_profit']], ['-100.00', '-40.00', '2026-01-01', '380.00']);
    eq(count($o['by_month']), 12);
    refuses('bad_amount', fn () => SaleProfit::figures($l, '1', ['commission' => '-1']));
    refuses('bad_option', fn () => BusinessOverview::overview($l, ['from' => '2026-02-02', 'to' => '2026-02-01']));
});

t('year close: once, balanced, and out of profit and loss', function () {
    $l = new Ledger();
    foreach ([['cash', '1010', 'asset', null], ['cap', '3010', 'equity', null], ['re', '3200', 'equity', 'equity'], ['rev', '4010', 'income', null], ['rent', '6010', 'expense', null]] as [$id, $code, $type, $role]) {
        $l->addAccount(['id' => $id, 'code' => $code, 'name' => $code, 'type' => $type] + ($role ? ['role' => $role] : []));
    }
    $l->record(['key' => 'a', 'date' => '2026-03-10', 'lines' => [['account' => 'cash', 'debit' => '3000.00', 'credit' => '0'], ['account' => 'rev', 'debit' => '0', 'credit' => '3000.00']]]);
    $l->record(['key' => 'b', 'date' => '2026-05-10', 'lines' => [['account' => 'rent', 'debit' => '800.00', 'credit' => '0'], ['account' => 'cash', 'debit' => '0', 'credit' => '800.00']]]);
    $r = YearClose::close($l, 2026);
    eq([$r['status'], $r['net_profit']], ['closed', '2200.00']);
    $again = YearClose::close($l, 2026);
    eq([$again['status'], $again['entry'] === $r['entry']], ['already_closed', true]);
    eq(Reports::profitAndLoss($l, '2026-01-01', '2026-12-31')['net_profit'], '2200.00');
    $bs = Reports::balanceSheet($l, '2026-12-31');
    eq([$bs['equity']['3200'], $bs['current_year_profit'], $bs['balanced']], ['2200.00', '0.00', true]);
    eq(YearClose::close($l, 2027)['status'], 'nothing');
    refuses('bad_option', fn () => YearClose::close($l, 0));
});

t('assets: a machine is bought, depreciated, caught up and sold', function () {
    $l = new Ledger();
    foreach ([['cash', '1010', 'asset', 'cash'], ['ap', '2100', 'liability', 'payable'], ['fa', '1521', 'asset', 'fixed_asset'], ['acd', '1522', 'asset', 'accumulated_depreciation'],
        ['dep', '5314', 'expense', 'depreciation_expense'], ['gain', '4900', 'income', 'asset_gain'], ['loss', '5900', 'expense', 'asset_loss']] as [$id, $code, $type, $role]) {
        $l->addAccount(['id' => $id, 'code' => $code, 'name' => $code, 'type' => $type, 'role' => $role]);
    }
    $m = ['id' => 'm1', 'cost' => '12000.00', 'salvage' => '0', 'life_months' => 12, 'method' => 'straight_line', 'start' => '2026-01-01'];
    eq(Assets::accumulatedAt($m, '2026-06-01'), '5000.00');
    $l->documents()->sync(Assets::documentKind('acquire'), 'm1', 1, Assets::entries($l, 'acquire', $m + ['date' => '2026-01-01']));
    eq(Assets::depreciate($l, [$m], '2026-01')['charged'], 0);
    $r = Assets::depreciate($l, [$m], '2026-06');
    eq([$r['charged'], $r['total']], [1, '5000.00']);
    eq(Assets::depreciate($l, [$m], '2026-06')['skipped'], 1);
    $l->documents()->sync(Assets::documentKind('dispose'), 'm1', 1, Assets::entries($l, 'dispose', $m + ['date' => '2026-06-30', 'proceeds' => '9000.00']));
    $tb = [];
    foreach ($l->trialBalance()['rows'] as $row) {
        $tb[$row['code']] = $row['balance'];
    }
    eq([$tb['1521'], $tb['1522'], $tb['4900'], $tb['1010']], ['0.00', '0.00', '-2000.00', '9000.00']);
    refuses('bad_date', fn () => Assets::depreciate($l, [$m], '2026-13'));
    refuses('bad_option', fn () => Assets::entries($l, 'dispose', ['id' => 'nope', 'cost' => '1.00', 'date' => '2026-07-01']));
});

t('health: finds planted damage, quiet on a clean ledger', function () {
    $l = new Ledger();
    foreach ([['cash', '1010', 'asset', 'cash'], ['inv', '1200', 'asset', 'inventory'], ['rev', '4010', 'income', 'revenue']] as [$id, $code, $type, $role]) {
        $l->addAccount(['id' => $id, 'code' => $code, 'name' => $code, 'type' => $type, 'role' => $role]);
    }
    $l->record(['key' => 'a', 'date' => '2026-03-01', 'lines' => [['account' => 'cash', 'debit' => '100.00', 'credit' => '0'], ['account' => 'rev', 'debit' => '0', 'credit' => '100.00']]]);
    eq($l->health(), ['ok' => true, 'findings' => []]);
    $l->record(['key' => 'b', 'date' => '2026-03-02', 'lines' => [['account' => 'cash', 'debit' => '5.00', 'credit' => '0'], ['account' => 'inv', 'debit' => '0', 'credit' => '5.00']]]);
    $r = $l->health();
    eq([$r['ok'], $r['findings'][0]['check'], $r['findings'][0]['fix'], $r['findings'][0]['balance']], [false, 'wrong_side', 'review', '-5.00']);
    $l->documents()->sync('sales', '7', 1, [['date' => '2026-03-03', 'lines' => [['account' => 'cash', 'debit' => '9.00', 'credit' => '0'], ['account' => 'rev', 'debit' => '0', 'credit' => '9.00']]]]);
    eq(count($l->health(['documents' => ['sales' => ['7']]])['findings']), 1);
    $o = $l->health(['documents' => ['sales' => []]])['findings'];
    eq([$o[0]['check'], $o[0]['subject'], $o[0]['left_behind'], $o[0]['fix']], ['orphan_posting', 'sales:7', '9.00', 'reverse']);
    $l->documents()->delete('sales', '7');
    eq(count($l->health(['documents' => ['sales' => []]])['findings']), 1);
});

t('health part 2: inventory against stock, cost shortfall, coverage', function () {
    $l = new Ledger();
    foreach ([['cash', '1010', 'asset', 'cash'], ['inv', '1200', 'asset', 'inventory'], ['rev', '4010', 'income', 'revenue']] as [$id, $code, $type, $role]) {
        $l->addAccount(['id' => $id, 'code' => $code, 'name' => $code, 'type' => $type, 'role' => $role]);
    }
    $l->documents()->sync('purchases', 'p1', 1, [['date' => '2026-03-01', 'lines' => [['account' => 'inv', 'debit' => '50.00', 'credit' => '0'], ['account' => 'cash', 'debit' => '0', 'credit' => '50.00']]]]);
    $l->documents()->sync('expenses', 'e1', 1, [['date' => '2026-03-02', 'lines' => [['account' => 'inv', 'debit' => '10.00', 'credit' => '0'], ['account' => 'cash', 'debit' => '0', 'credit' => '10.00']]]]);
    $f = $l->health(['inventory' => true, 'stock_value' => '50.00'])['findings'];
    eq([$f[0]['check'], $f[0]['subject'], $f[0]['suggested'], $f[1]['check'], $f[1]['difference']], ['inventory_source', 'expenses', 'expense', 'inventory_gap', '10.00']);
    $f = $l->health(['sale_costs' => [['id' => 's1', 'posted' => '0', 'after' => '12.00'], ['id' => 's2', 'posted' => '5.00', 'after' => '5.00']]])['findings'];
    eq([count($f), $f[0]['subject'], $f[0]['fix']], [1, 's1', 'recalculate']);
    $f = $l->health(['should_have' => [['kind' => 'sales', 'id' => '9', 'amount' => '4.00'], ['kind' => 'purchases', 'id' => 'p1', 'amount' => '50.00']]])['findings'];
    eq([count($f), $f[0]['subject'], $f[0]['cause'], $f[0]['severity'], $f[0]['fix']], [1, 'sales:9', 'posting_failed', 'error', 'repost']);
});

t('bank accounts: link, pocket, adjustment history, transfer with difference', function () {
    $l = new Ledger();
    foreach ([['bank', '1020', 'asset'], ['pocket', '1021', 'asset'], ['till', '1015', 'asset'], ['eq', '3000', 'equity'], ['exp', '6900', 'expense']] as [$id, $code, $type]) {
        $l->addAccount(['id' => $id, 'code' => $code, 'name' => $id, 'type' => $type]);
    }
    $l->setRole('eq', 'equity');
    $l->setRole('exp', 'expense');
    $b = $l->bankAccounts();
    $b->link(['id' => 'main', 'account' => 'bank', 'name' => 'Main bank']);
    $b->link(['id' => 'tax', 'account' => 'pocket', 'parent' => 'main']);
    $b->link(['id' => 'till', 'account' => 'till']);
    $r = $b->adjust('main', '100.00', '2026-05-01', 'Opening count');
    eq([$r['before'], $r['after'], $r['delta'], $r['posted']], ['0.00', '100.00', '100.00', true]);
    $b->transfer(['id' => 't1', 'from' => 'main', 'to' => 'tax', 'amount' => '30.00', 'date' => '2026-05-02', 'difference' => '-1.00']);
    eq([$b->balance('main'), $b->balance('tax')], ['70.00', '29.00']);
    refuses('negative_balance', fn () => $b->transfer(['id' => 't2', 'from' => 'main', 'to' => 'till', 'amount' => '70.01', 'date' => '2026-05-03']));
    $b->setAllowNegative(true);
    $b->transfer(['id' => 't2', 'from' => 'main', 'to' => 'till', 'amount' => '70.01', 'date' => '2026-05-03']);
    eq($b->balance('main'), '-0.01');
    eq(array_column($b->accounts(), 'virtual', 'id'), ['main' => false, 'tax' => true, 'till' => false]);
    eq(count($b->adjustments('main')), 1);
    refuses('reason_required', fn () => $b->adjust('main', '5.00', '2026-05-04', ''));
});

t('reconciliation: CSV import, auto-match, manual match, ignore, finish (the worked example of the reference)', function () {
    $l = new Ledger();
    foreach ([['bank', '1020', 'asset'], ['rev', '4000', 'income'], ['exp', '6900', 'expense']] as [$id, $code, $type]) {
        $l->addAccount(['id' => $id, 'code' => $code, 'name' => $id, 'type' => $type]);
    }
    $line = fn ($a, $d, $c) => ['account' => $a, 'debit' => $d, 'credit' => $c];
    $l->record(['key' => 'in:1', 'date' => '2026-05-01', 'lines' => [$line('bank', '100.00', '0'), $line('rev', '0', '100.00')]]);
    $l->record(['key' => 'out:1', 'date' => '2026-05-03', 'lines' => [$line('exp', '40.00', '0'), $line('bank', '0', '40.00')]]);
    $l->bankAccounts()->link(['id' => 'main', 'account' => 'bank']);
    $r = $l->reconciliation();
    $r->importCsv('may', 'main', "Date,Description,Amount,Balance\n2026-05-02,Deposit,100.00,100.00\n2026-05-04,\"Card fee, May\",-2.00,98.00\n");
    eq($r->autoMatch('may'), 1);
    $r->ignore('may', 2);
    $rep = $r->finish('may');
    eq([$rep['status'], $rep['counts']['matched'], $rep['difference'], array_column($rep['outstanding'], 'key')], ['finished', 1, '-2.00', ['out:1']]);
    refuses('statement_finished', fn () => $r->unmatch('may', 1));
});

t('repair: preview, reclassify and repeat (the worked example of the reference)', function () {
    $l = new Ledger();
    foreach ([['cash', '1010', 'asset'], ['sales', '4010', 'income'], ['other', '4020', 'income']] as [$id, $code, $type]) {
        $l->addAccount(['id' => $id, 'code' => $code, 'name' => $id, 'type' => $type]);
    }
    $l->record(['key' => 'm:1', 'id' => 'e1', 'date' => '2026-01-10', 'lines' => [
        ['account' => 'cash', 'debit' => '100.00', 'credit' => '0'], ['account' => 'sales', 'debit' => '0', 'credit' => '100.00']]]);
    $p = $l->preview(fn () => Repair::reclassify($l, [['entry' => 'e1', 'line' => 2]], 'other'));
    eq(array_column($p['changes'], 'net', 'code'), ['4010' => '100.00', '4020' => '-100.00']);
    eq(array_column($p['changes'], 'effect', 'code'), ['4010' => '-100.00', '4020' => '100.00']);
    eq($p['entries'], 1);
    eq(count($l->export('XXX')['journals']), 1);
    $r = Repair::reclassify($l, [['entry' => 'e1', 'line' => 2]], 'other', ['reason' => 'wrong account']);
    eq([$r['moved'], $r['skipped'], count($r['entries'])], [1, 0, 1]);
    eq($l->journal($r['entries'][0])['date'], '2026-01-10');
    $again = Repair::reclassify($l, [['entry' => 'e1', 'line' => 2]], 'other');
    eq([$again['moved'], $again['skipped'], count($again['entries'])], [0, 1, 0]);
    eq(count($l->export('XXX')['journals']), 2);
    $tb = array_column($l->trialBalance('2026-01-31')['rows'], 'balance', 'code');
    eq($tb, ['1010' => '100.00', '4010' => '0.00', '4020' => '-100.00']);
    refuses('unknown_entry', fn () => Repair::reclassify($l, [['entry' => 'nope', 'line' => 1]], 'other'));
});

t('health advice: every check has English and Indonesian wording with the same keys and placeholders', function () {
    $en = HealthAdvice::texts('en');
    $id = HealthAdvice::texts('id');
    $flat = function (array $a, string $p = '') use (&$flat): array {
        $out = [];
        foreach ($a as $k => $v) {
            is_array($v) ? $out += $flat($v, "$p$k.") : $out["$p$k"] = $v;
        }
        return $out;
    };
    $fe = $flat($en);
    $fi = $flat($id);
    eq(array_keys($fe), array_keys($fi), 'same keys');
    foreach ($fe as $k => $text) {
        preg_match_all('/:[a-z]+/', $text, $a);
        preg_match_all('/:[a-z]+/', $fi[$k], $b);
        eq($a[0], $b[0], "placeholders of $k");
        ok($text !== '' && $fi[$k] !== '' && $text !== $fi[$k], "wording of $k");
    }
    // Every check Health can make, every fix and every cause is covered.
    $src = file_get_contents(__DIR__ . '/../src/Health.php');
    preg_match_all("/self::finding\\('([a-z_]+)'/", $src, $m);
    foreach (array_unique($m[1]) as $check) {
        ok(isset($en['checks'][$check]), "advice for $check");
        foreach (['title', 'what', 'why', 'impact', 'how'] as $part) {
            ok(isset($en['checks'][$check][$part]), "$check $part");
        }
    }
    foreach (Health::FIXES as $fix) {
        ok(isset($en['fixes'][$fix]), "fix label $fix");
    }
    eq(HealthAdvice::checks(), array_keys($id['checks']));
    refuses('bad_option', fn () => HealthAdvice::texts('fr'));
});

t('health advice: lights, amounts and a check with no wording of its own', function () {
    $f = [
        ['check' => 'unbalanced', 'severity' => 'error', 'fix' => 'review', 'subject' => 'e1', 'debit' => '1234.50', 'credit' => '0'],
        ['check' => 'made_up', 'severity' => 'info', 'fix' => 'review', 'subject' => 'x'],
    ];
    $en = HealthAdvice::advise($f, 'en');
    eq([$en['light'], $en['healthy'], $en['counts']], ['red', false, ['red' => 1, 'yellow' => 0, 'blue' => 1]]);
    eq($en['checks'][0]['amount'], '1234.50');
    ok(str_contains($en['checks'][0]['impact'], '1,234.50'));
    ok(str_contains(HealthAdvice::advise($f, 'id')['checks'][0]['impact'], '1.234,50'));
    eq([$en['checks'][1]['light'], $en['checks'][1]['title']], ['blue', 'Check: made_up']);
    $info = HealthAdvice::advise([$f[1]]);
    eq([$info['light'], $info['healthy']], ['green', true]);
});

t('health nightly: info is not counted, each run is kept, a bad time is refused', function () {
    $l = new Ledger();
    eq($l->lastHealth(), null);
    $n = new HealthNightly((new ReflectionProperty(Ledger::class, 'db'))->getValue($l), 'default');
    $s = $n->record([
        ['check' => 'wrong_side', 'severity' => 'warning'], ['check' => 'wrong_side', 'severity' => 'warning'],
        ['check' => 'inventory_source', 'severity' => 'info'],
    ], '2026-05-01T01:00:00');
    eq($s, ['checked_at' => '2026-05-01T01:00:00', 'ok' => false, 'problems' => 2, 'checks' => ['wrong_side' => 2]]);
    $l->healthNightly([], '2026-05-02T01:00:00');
    eq($l->lastHealth(), ['checked_at' => '2026-05-02T01:00:00', 'ok' => true, 'problems' => 0, 'checks' => []]);
    refuses('bad_date', fn () => $l->healthNightly([], 'last night'));
});

t('csv and plain text: the documented example runs, text survives, bad sets are refused', function () {
    $l = new Ledger();
    $l->addAccount(['id' => 'cash', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset', 'role' => 'cash']);
    $l->addAccount(['id' => 'sales', 'code' => '4010', 'name' => 'Sales', 'type' => 'income']);
    $l->record(['id' => 'e1', 'key' => 'sale:1:1', 'date' => '2026-03-01', 'memo' => 'Coffee, 2 "cups"', 'lines' => [
        ['account' => 'cash', 'debit' => '10.50', 'credit' => '0'], ['account' => 'sales', 'debit' => '0', 'credit' => '10.50']]]);
    $f = $l->exportCsv();
    eq($f['lines'], "entry,position,account,debit,credit,memo\r\ne1,1,cash,10.50,0.00,\r\ne1,2,sales,0.00,10.50,\r\n");
    ok(str_contains($f['entries'], '"Coffee, 2 ""cups"""'));
    $copy = new Ledger();
    eq(array_values(array_unique($copy->importCsv($f)['journals'])), ['created']);
    eq($copy->exportCsv(), $f);
    eq($copy->importCsv($f, true)['journals'], ['sale:1:1' => 'unchanged']);
    ok(str_contains($l->exportText('USD'), "2026-03-01 * (sale:1:1) Coffee, 2 \"cups\"\n    ; id: e1\n    Assets:Cash  10.50 USD\n    Income:Sales  -10.50 USD\n"));
    refuses('bad_document', fn () => (new Ledger())->importCsv(['accounts' => "id,code\r\n", 'entries' => '', 'lines' => '']));
});

t('sync: the documented example runs, the HTTP handler is off by default and guarded by a secret', function () {
    $mk = function () {
        $l = new Ledger();
        $l->addAccount(['id' => 'cash', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset']);
        $l->addAccount(['id' => 'sales', 'code' => '4010', 'name' => 'Sales', 'type' => 'income']);
        return $l;
    };
    $host = $mk();
    $engine = $mk();
    $host->record(['key' => 'sale:1:1', 'date' => '2026-03-01', 'lines' => [
        ['account' => 'cash', 'debit' => '10.00', 'credit' => '0'], ['account' => 'sales', 'debit' => '0', 'credit' => '10.00']]]);
    $feed = $host->sync()->changes(null, 'engine');
    eq($feed['cursor'], '1');
    $report = $engine->sync()->apply(['origin' => 'host'] + $feed);
    eq($report['journals'], ['sale:1:1' => 'created']);
    eq($engine->sync()->changes('1', 'host')['journals'], []);
    eq($engine->sync()->changes(null, 'host')['journals'], []);
    eq($engine->sync()->snapshot('USD')['journals'][0]['origin'], 'host');
    eq($engine->sync()->health()['ok'], true);
    refuses('bad_option', fn () => $host->sync()->changes('abc'));
    refuses('bad_option', fn () => $host->sync()->changes(null, null, 0));

    eq(Sync::handle($host, null, 'GET', [], ['op' => 'health'], '')['status'], 403);
    eq(Sync::handle($host, '', 'GET', ['x-sync-secret' => ''], ['op' => 'health'], '')['body'], ['error' => 'sync_off']);
    eq(Sync::handle($host, 's3cret', 'GET', ['x-sync-secret' => 'wrong'], ['op' => 'health'], '')['body'], ['error' => 'bad_secret']);
    eq(Sync::handle($host, 's3cret', 'GET', [], ['op' => 'health'], '')['status'], 403);
    $h = ['x-sync-secret' => 's3cret'];
    eq(Sync::handle($host, 's3cret', 'GET', $h, ['op' => 'changes', 'since' => '0'], '')['body']['cursor'], '1');
    eq(Sync::handle($host, 's3cret', 'GET', $h, ['op' => 'apply'], '{}')['status'], 405);
    eq(Sync::handle($host, 's3cret', 'POST', $h, ['op' => 'apply'], 'nope')['status'], 400);
    $res = Sync::handle($engine, 's3cret', 'POST', $h, ['op' => 'apply', 'dry_run' => '1'], json_encode(['origin' => 'host'] + $feed));
    eq($res['body']['journals'], ['sale:1:1' => 'unchanged']);
    eq(Sync::handle($host, 's3cret', 'GET', $h, ['op' => 'changes', 'since' => 'x'], '')['body']['error'], 'bad_option');
    eq(Sync::handle($host, 's3cret', 'GET', $h, ['op' => 'nope'], '')['status'], 404);
});

t('storage: the SQLite driver is the default and leaves statements as written', function () {
    $d = new \OpenAccountingBlock\Storage\SqliteDriver();
    eq($d->name(), 'sqlite');
    eq($d->translate('INSERT OR IGNORE INTO t (a) VALUES (?)'), 'INSERT OR IGNORE INTO t (a) VALUES (?)');
    eq(\OpenAccountingBlock\Storage\Storage::fromDsn('sqlite::memory:')->name(), 'sqlite');
    eq(\OpenAccountingBlock\Storage\Storage::fromDsn('mysql:host=x;dbname=y')->name(), 'mysql');
    $l = new Ledger(new \OpenAccountingBlock\Storage\SqliteDriver());
    eq(count($l->companies()), 1);
});
t('storage: the MySQL driver rewrites the engine statements (text check, no server needed)', function () {
    $d = new \OpenAccountingBlock\Storage\MysqlDriver('mysql:host=localhost;dbname=scratch');
    eq($d->translate('INSERT OR IGNORE INTO companies (id) VALUES (?)'), 'INSERT IGNORE INTO companies (id) VALUES (?)');
    eq($d->translate('INSERT OR REPLACE INTO rates (a) VALUES (?)'), 'REPLACE INTO rates (a) VALUES (?)');
    eq(
        $d->translate('INSERT INTO settings (company_id, name, value) VALUES (?, ?, ?) ON CONFLICT(company_id, name) DO UPDATE SET value = excluded.value'),
        'INSERT INTO settings (company_id, name, value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)'
    );
    eq($d->translate('SELECT id FROM journals WHERE company_id = ? AND key = ? AND memo = \'key\''), 'SELECT id FROM journals WHERE company_id = ? AND `key` = ? AND memo = \'key\'');
    eq($d->translate('PRAGMA foreign_keys = OFF'), 'SET FOREIGN_KEY_CHECKS = 0');
    eq($d->translate('CREATE UNIQUE INDEX IF NOT EXISTS accounts_role ON accounts(company_id, role) WHERE role IS NOT NULL'), 'CREATE UNIQUE INDEX accounts_role ON accounts(company_id, role)');
    eq($d->translate('ALTER TABLE journals ADD COLUMN link TEXT'), 'ALTER TABLE journals ADD COLUMN link VARCHAR(191)');
    $ddl = $d->translate("CREATE TABLE lines (\n  journal_id TEXT NOT NULL REFERENCES journals(id) ON DELETE CASCADE, n INTEGER NOT NULL,\n  memo TEXT, PRIMARY KEY (journal_id, n)\n)");
    ok(str_contains($ddl, 'journal_id VARCHAR(191) NOT NULL'));
    ok(str_contains($ddl, 'n BIGINT NOT NULL'));
    ok(str_contains($ddl, 'memo TEXT'));
    ok(!str_contains($ddl, 'journal_id VARCHAR(191) NOT NULL REFERENCES'));
    ok(str_contains($ddl, 'FOREIGN KEY (journal_id) REFERENCES journals(id) ON DELETE CASCADE)'));
    ok(str_ends_with($ddl, 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin'));
    $j = $d->translate('CREATE TABLE journals (seq INTEGER PRIMARY KEY AUTOINCREMENT, key TEXT NOT NULL)');
    ok(str_contains($j, 'seq BIGINT AUTO_INCREMENT PRIMARY KEY') && str_contains($j, '`key` VARCHAR(191) NOT NULL'));
    // Found on a live MariaDB: LINES is a reserved word, the pending-sync order has no rowid, and a table made inside a transaction must not be created again.
    ok(str_starts_with($ddl, 'CREATE TABLE `lines` ('));
    eq($d->translate('SELECT * FROM lines WHERE journal_id = ?'), 'SELECT * FROM `lines` WHERE journal_id = ?');
    eq($d->translate('SELECT key FROM sync_pending WHERE company_id = ? ORDER BY rowid'), 'SELECT `key` FROM sync_pending WHERE company_id = ? ORDER BY seq');
    ok(str_contains($d->translate('CREATE TABLE IF NOT EXISTS sync_pending (company_id TEXT NOT NULL, key TEXT NOT NULL, PRIMARY KEY (company_id, key))'), 'seq BIGINT NOT NULL AUTO_INCREMENT, UNIQUE KEY sync_pending_seq (seq)'));
});

require __DIR__ . '/../laravel/src/DocumentEvent.php';
require __DIR__ . '/../laravel/src/DocumentListener.php';

/** A stand-in for a host event: no framework needed. */
final class StubDocumentEvent implements \OpenAccountingBlock\Laravel\DocumentEvent
{
    public function __construct(private string $id, private int $rev, private string $amount, private bool $gone = false, private ?string $co = null, private ?string $prefix = null)
    {
    }
    public function kind(): string { return 'sales'; }
    public function id(): string { return $this->id; }
    public function revision(): int { return $this->rev; }
    public function deleted(): bool { return $this->gone; }
    public function company(): ?string { return $this->co; }
    public function entries(): array
    {
        $a = $this->amount;
        $p = $this->prefix ?? ($this->co === null ? '' : $this->co . '-');
        return [['date' => '2026-01-05', 'lines' => [['account' => $p . 'cash', 'debit' => $a, 'credit' => '0'], ['account' => $p . 'rev', 'debit' => '0', 'credit' => $a]]]];
    }
}

t('laravel adapter: events reach Documents::sync, repeats change nothing, delete takes back, companies stay apart', function () {
    $ledger = new Ledger();
    $ledger->addAccount(['id' => 'cash', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset']);
    $ledger->addAccount(['id' => 'rev', 'code' => '4010', 'name' => 'Sales', 'type' => 'income']);
    $ledger->addCompany(['id' => 'co-b', 'name' => 'B', 'currency' => 'IDR']);
    $b = $ledger->company('co-b');
    $b->addAccount(['id' => 'co-b-cash', 'code' => '1011', 'name' => 'Cash', 'type' => 'asset']);
    $b->addAccount(['id' => 'co-b-rev', 'code' => '4011', 'name' => 'Sales', 'type' => 'income']);
    $listener = new \OpenAccountingBlock\Laravel\DocumentListener($ledger);
    eq($listener->handle(new StubDocumentEvent('S-1', 1, '100.00'))['created'], 1);
    eq($listener->handle(new StubDocumentEvent('S-1', 1, '100.00'))['unchanged'], 1);
    eq($listener->handle(new StubDocumentEvent('S-1', 2, '120.00'))['reposted'], 1);
    eq($listener->handle(new StubDocumentEvent('S-1', 2, '120.00'))['unchanged'], 1);
    eq($ledger->trialBalance()['rows'][0]['balance'], '120.00');
    $listener->handle(new StubDocumentEvent('S-1', 1, '70.00', false, 'co-b'));
    eq($ledger->trialBalance()['rows'][0]['balance'], '120.00', 'default company untouched by the other');
    eq($b->trialBalance()['rows'][0]['balance'], '70.00');
    eq($listener->handle(new StubDocumentEvent('S-1', 3, '0', true))['reversed'], 1);
    eq($ledger->trialBalance()['rows'][0]['balance'], '0.00');
    $named = new \OpenAccountingBlock\Laravel\DocumentListener($ledger, 'co-b');
    $named->handle(new StubDocumentEvent('S-2', 1, '5.00', false, null, 'co-b-'));
    eq($b->trialBalance()['rows'][0]['balance'], '75.00', 'configured default company');
    refuses('unknown_company', fn () => $listener->handle(new StubDocumentEvent('S-9', 1, '5.00', false, 'nope')));
});

echo "\nunit: " . ($n - $failed) . " passed, $failed failed\n";
exit($failed ? 1 : 0);
