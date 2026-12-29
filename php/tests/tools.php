<?php
declare(strict_types=1);

// Protocol test: spawns php/bin/oab-tools and talks to it over stdio, as an agent client would.
require __DIR__ . '/bootstrap.php';

use OpenAccountingBlock\AgentTools;
use OpenAccountingBlock\Ledger;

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
        echo "FAIL $name: " . $e->getMessage() . "\n";
    }
}
function eq(mixed $got, mixed $want, string $msg = ''): void
{
    if ($got !== $want) {
        throw new RuntimeException(($msg ? "$msg: " : '') . 'got ' . json_encode($got) . ' want ' . json_encode($want));
    }
}

$file = tempnam(sys_get_temp_dir(), 'oabtools') ?: throw new RuntimeException('no temp file');
$seed = new Ledger('sqlite:' . $file);
$seed->addAccount(['id' => 'cash', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset']);
$seed->addAccount(['id' => 'rev', 'code' => '4010', 'name' => 'Sales', 'type' => 'income']);
$seed->record(['key' => 'seed:1', 'date' => '2026-01-05', 'status' => 'posted', 'memo' => 'seed', 'lines' => [
    ['account' => 'cash', 'debit' => '100.00', 'credit' => '0'], ['account' => 'rev', 'debit' => '0', 'credit' => '100.00']]]);
$seed->addCompany(['id' => 'co-b', 'name' => 'B', 'currency' => 'IDR']);
$b = $seed->company('co-b');
$b->addAccount(['id' => 'b-cash', 'code' => '1010', 'name' => 'Cash B', 'type' => 'asset']);
unset($seed, $b);

/** One session: send the requests (arrays), return the answers keyed by id. */
function session(string $file, array $requests, array $env = []): array
{
    $cmd = [PHP_BINARY, __DIR__ . '/../bin/oab-tools'];
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['OAB_TOOLS_DB' => $file] + $env + array_filter(['SystemRoot' => getenv('SystemRoot') ?: null]));
    if (!is_resource($p)) {
        throw new RuntimeException('cannot start the tool');
    }
    foreach ($requests as $r) {
        fwrite($pipes[0], (is_string($r) ? $r : json_encode($r)) . "\n");
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($p);
    $answers = [];
    foreach (array_filter(explode("\n", $out)) as $line) {
        $a = json_decode($line, true);
        $answers[$a['id'] ?? 'null'] = $a;
    }
    return $answers;
}
function call(int $id, string $tool, array $args = []): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]];
}
function body(array $answer): array
{
    return json_decode($answer['result']['content'][0]['text'], true);
}
function journalCount(string $file, string $company = 'default'): int
{
    $db = new PDO('sqlite:' . $file);
    return (int) $db->query('SELECT COUNT(*) FROM journals')->fetchColumn();
}
$init = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => AgentTools::PROTOCOL, 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']]];
$note = ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'];

t('handshake: initialize answers, a notification gets no answer, ping works', function () use ($file, $init, $note) {
    $a = session($file, [$init, $note, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']]);
    eq($a[1]['result']['protocolVersion'], AgentTools::PROTOCOL);
    eq($a[1]['result']['serverInfo']['name'], 'oab-tools');
    eq(count($a), 2, 'no answer to the notification');
});

t('tools/list: exactly five tools, each with a description and an object schema', function () use ($file, $init) {
    $a = session($file, [$init, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']]);
    $names = array_column($a[2]['result']['tools'], 'name');
    eq($names, ['list_accounts', 'trial_balance', 'health', 'get_entry', 'propose_entry']);
    foreach ($a[2]['result']['tools'] as $tool) {
        eq($tool['inputSchema']['type'], 'object');
        if (trim($tool['description']) === '') {
            throw new RuntimeException($tool['name'] . ' has no description');
        }
    }
});

t('reads: accounts, trial balance (with a date), health, entry by id and by key', function () use ($file) {
    $a = session($file, [call(2, 'list_accounts'), call(3, 'trial_balance'), call(4, 'trial_balance', ['as_of' => '2026-01-01']), call(5, 'health'), call(6, 'get_entry', ['key' => 'seed:1'])]);
    eq(array_column(body($a[2])['accounts'], 'code'), ['1010', '4010']);
    eq(body($a[3])['rows'][0]['balance'], '100.00');
    eq(body($a[4])['rows'], []);
    eq(body($a[5])['ok'], true);
    $e = body($a[6]);
    eq($e['lines'][0]['debit'], '100.00');
    $again = session($file, [call(2, 'get_entry', ['id' => $e['id']])]);
    eq(body($again[2])['key'], 'seed:1');
});

t('refusals come back as a tool error with the engine code, not a crash', function () use ($file) {
    $a = session($file, [call(2, 'get_entry', ['key' => 'nope']), call(3, 'trial_balance', ['as_of' => 'tomorrow']), call(4, 'propose_entry', ['key' => 'k', 'date' => '2026-02-01', 'lines' => [['account' => 'cash', 'debit' => '5.00'], ['account' => 'rev', 'credit' => '4.00']]])]);
    eq($a[2]['result']['isError'], true);
    eq(body($a[2])['code'], 'unknown_entry');
    eq(body($a[3])['code'], 'bad_date');
    eq(body($a[4])['code'], 'unbalanced');
});

t('bad input: garbage line, unknown method, missing method', function () use ($file) {
    $a = session($file, ['not json', ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'nope/nope'], ['jsonrpc' => '2.0', 'id' => 8]]);
    eq($a['null']['error']['code'], -32700);
    eq($a[7]['error']['code'], -32601);
    eq($a[8]['error']['code'], -32600);
});

t('propose_entry waits in the queue: pending, preview written by the engine, nothing booked, a replay is the same', function () use ($file) {
    $before = journalCount($file);
    $args = ['key' => 'bank:row-1', 'date' => '2026-02-01', 'memo' => 'CHECK: guess', 'lines' => [['account' => 'cash', 'debit' => '25.00'], ['account' => 'rev', 'credit' => '25.00']]];
    $a = session($file, [call(2, 'propose_entry', $args), call(3, 'propose_entry', $args), call(4, 'propose_entry', ['status' => 'posted'] + $args)]);
    $p = body($a[2]);
    eq($p['status'], 'pending');
    eq($p['replayed'], false);
    eq(body($a[3])['replayed'], true);
    eq(body($a[3])['id'], $p['id']);
    eq($a[4]['result']['isError'], false, 'unknown extra field "status" is dropped, not obeyed');
    eq(body($a[4])['status'], 'pending');
    eq(journalCount($file), $before, 'no entry was booked');
    $q = session($file, [call(2, 'propose_entry', ['key' => 'bank:row-1', 'date' => '2026-02-02', 'lines' => $args['lines']])]);
    eq(body($q[2])['code'], 'key_conflict');
});

t('no write path to posted entries: no tool can post, approve, reverse or delete, and the tool list never grows', function () use ($file, $init) {
    $before = journalCount($file);
    $tries = ['post_entry', 'approve_proposal', 'reverse_entry', 'delete_entry', 'amend_entry', 'record', 'post_draft', 'execute_proposal', 'propose_entry ', 'LIST_ACCOUNTS', ''];
    $reqs = [];
    foreach ($tries as $i => $tool) {
        $reqs[] = call(10 + $i, $tool, ['id' => 'x', 'key' => 'k', 'status' => 'posted']);
    }
    $a = session($file, $reqs);
    foreach ($tries as $i => $tool) {
        eq($a[10 + $i]['error']['code'], -32602, "tool '$tool' refused");
    }
    eq(journalCount($file), $before);
    $names = array_column(AgentTools::definitions(), 'name');
    eq($names, AgentTools::NAMES);
    foreach ($names as $name) {
        if (preg_match('/post|approve|reject|reverse|amend|delete|execute|record|import|sync/', $name)) {
            throw new RuntimeException("tool $name looks like a write");
        }
    }
    $src = file_get_contents(__DIR__ . '/../src/AgentTools.php');
    foreach (['->record(', '->reverse(', '->amend(', '->postDraft(', '->approve(', '->execute(', '->reject(', 'syncEntry', 'importAll'] as $bad) {
        if (str_contains($src, $bad)) {
            throw new RuntimeException("AgentTools calls $bad");
        }
    }
});

t('two companies: a tool sees only the company it is bound to', function () use ($file) {
    $a = session($file, [call(2, 'list_accounts'), call(3, 'trial_balance'), call(4, 'get_entry', ['key' => 'seed:1']), call(5, 'propose_entry', ['key' => 'only-b', 'date' => '2026-02-01', 'lines' => [['account' => 'b-cash', 'debit' => '1.00'], ['account' => 'b-cash', 'credit' => '1.00']]])], ['OAB_TOOLS_COMPANY' => 'co-b']);
    eq(array_column(body($a[2])['accounts'], 'id'), ['b-cash']);
    eq(body($a[3])['rows'], []);
    eq(body($a[4])['code'], 'unknown_entry', 'the other company entry is not visible');
    $d = session($file, [call(2, 'propose_entry', ['key' => 'only-b', 'date' => '2026-02-01', 'lines' => [['account' => 'cash', 'debit' => '1.00'], ['account' => 'rev', 'credit' => '1.00']]])]);
    eq(body($d[2])['replayed'], false, 'the same key in the default company is a different proposal');
});

t('the tool refuses to start without a ledger path', function () {
    $p = proc_open([PHP_BINARY, __DIR__ . '/../bin/oab-tools'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_filter(['SystemRoot' => getenv('SystemRoot') ?: null]));
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    eq(proc_close($p), 2);
    if (!str_contains($err, 'OAB_TOOLS_DB')) {
        throw new RuntimeException('no hint about OAB_TOOLS_DB');
    }
});

@unlink($file);
echo "\ntools: " . ($n - $failed) . " passed, $failed failed\n";
exit($failed ? 1 : 0);
