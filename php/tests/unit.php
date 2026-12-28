<?php
declare(strict_types=1);

// Unit tests for the parts the conformance cases do not reach: money, import conflicts, dry run, file storage.
require __DIR__ . '/bootstrap.php';

use OpenAccountingBlock\Ledger;
use OpenAccountingBlock\LedgerException;
use OpenAccountingBlock\Money;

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

echo "\nunit: " . ($n - $failed) . " passed, $failed failed\n";
exit($failed ? 1 : 0);
