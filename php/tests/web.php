<?php
declare(strict_types=1);

// Web app test: starts the built-in PHP server on php/public (with its router) and sends real HTTP requests,
// the way a browser or a script would. Covers the JSON API (token, off by default, read only, two companies),
// the page shell and the sync handler with a company set.
require __DIR__ . '/bootstrap.php';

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

$file = tempnam(sys_get_temp_dir(), 'oabweb') ?: throw new RuntimeException('no temp file');
$seed = new Ledger('sqlite:' . $file);
$seed->addAccount(['id' => 'cash', 'code' => '1010', 'name' => 'Cash', 'type' => 'asset']);
$seed->addAccount(['id' => 'rev', 'code' => '4010', 'name' => 'Sales', 'type' => 'income']);
$seed->record(['key' => 'seed:1', 'date' => '2026-01-05', 'status' => 'posted', 'memo' => 'seed', 'lines' => [
    ['account' => 'cash', 'debit' => '100.00', 'credit' => '0'], ['account' => 'rev', 'debit' => '0', 'credit' => '100.00']]]);
$seed->addCompany(['id' => 'co-b', 'name' => 'B', 'currency' => 'IDR']);
$b = $seed->company('co-b');
$b->addAccount(['id' => 'b-cash', 'code' => '2020', 'name' => 'Cash B', 'type' => 'asset']);
unset($seed, $b);

/** Start the server on a free port with the given environment; returns [process, port]. */
function serve(string $file, array $env): array
{
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    for ($try = 0; $try < 20; $try++) {
        $port = random_int(20000, 40000);
        $cmd = [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../public', __DIR__ . '/../public/router.php'];
        $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, null, $env + array_filter(['SystemRoot' => getenv('SystemRoot') ?: null]));
        if (!is_resource($p)) {
            continue;
        }
        for ($i = 0; $i < 50; $i++) {
            $c = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
            if ($c) {
                fclose($c);
                return [$p, $port, $pipes];
            }
            if (!(proc_get_status($p)['running'])) {
                break;
            }
            usleep(100000);
        }
        proc_terminate($p);
    }
    throw new RuntimeException('cannot start the PHP server');
}

/** @return array{status:int,type:string,body:string,json:mixed} */
function get(int $port, string $path, array $headers = [], string $method = 'GET', string $body = ''): array
{
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body, 'ignore_errors' => true, 'timeout' => 10]]);
    $raw = @file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
    $status = 0;
    $type = '';
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) {
            $status = (int) $m[1];
        }
        if (stripos($h, 'content-type:') === 0) {
            $type = trim(substr($h, 13));
        }
    }
    return ['status' => $status, 'type' => $type, 'body' => (string) $raw, 'json' => json_decode((string) $raw, true)];
}

$auth = ['Authorization: Bearer s3cret'];
[$srv, $port] = serve($file, ['OAB_API_TOKEN' => 's3cret', 'OAB_API_DB' => $file]);
[$off, $offPort] = serve($file, ['OAB_API_DB' => $file]);

t('the API is off without a token: every request is refused with 403', function () use ($offPort) {
    $r = get($offPort, '/api.php?op=accounts', ['Authorization: Bearer anything']);
    eq($r['status'], 403);
    eq($r['json']['error'], 'api_off');
});

t('a missing or wrong token is refused with 401', function () use ($port) {
    eq(get($port, '/api.php?op=accounts')['status'], 401);
    $r = get($port, '/api.php?op=accounts', ['Authorization: Bearer nope']);
    eq([$r['status'], $r['json']['error']], [401, 'bad_token']);
});

t('the token may also come in X-Api-Token', function () use ($port) {
    eq(get($port, '/api.php?op=accounts', ['X-Api-Token: s3cret'])['status'], 200);
});

t('accounts and trial balance of the default company', function () use ($port, $auth) {
    $r = get($port, '/api.php?op=accounts', $auth);
    eq($r['status'], 200);
    eq(count($r['json']['accounts']), 2);
    $tb = get($port, '/api.php?op=trial_balance&as_of=2026-03-31', $auth)['json'];
    eq([$tb['debit'], $tb['credit'], $tb['balanced']], ['100.00', '100.00', true]);
    eq(get($port, '/api.php?op=trial_balance&as_of=2025-12-31', $auth)['json']['rows'], []);
});

t('profit and loss, balance sheet, health and one entry', function () use ($port, $auth) {
    $pl = get($port, '/api.php?op=profit_loss&from=2026-01-01&to=2026-12-31', $auth)['json'];
    eq($pl['net_profit'], '100.00');
    $bs = get($port, '/api.php?op=balance_sheet&as_of=2026-12-31', $auth)['json'];
    eq([$bs['total_assets'], $bs['balanced']], ['100.00', true]);
    eq(get($port, '/api.php?op=health', $auth)['json']['ok'], true);
    $e = get($port, '/api.php?op=entry&key=seed:1', $auth)['json'];
    eq($e['lines'][0]['debit'], '100.00');
});

t('entries: filters by date, status, account and text; a page; refusals', function () use ($port, $auth) {
    $all = get($port, '/api.php?op=entries', $auth)['json'];
    eq([$all['total'], $all['entries'][0]['key'], $all['entries'][0]['debit'], $all['entries'][0]['credit'], $all['entries'][0]['status']], [1, 'seed:1', '100.00', '100.00', 'posted']);
    eq(get($port, '/api.php?op=entries&from=2026-02-01', $auth)['json']['total'], 0);
    eq(get($port, '/api.php?op=entries&to=2026-01-05&account=rev', $auth)['json']['total'], 1);
    eq(get($port, '/api.php?op=entries&account=nope', $auth)['json']['total'], 0);
    eq(get($port, '/api.php?op=entries&status=draft', $auth)['json']['total'], 0);
    eq(get($port, '/api.php?op=entries&text=SEE', $auth)['json']['total'], 1, 'memo match ignores case');
    eq(get($port, '/api.php?op=entries&text=%25', $auth)['json']['total'], 0, 'a percent sign is literal');
    eq(get($port, '/api.php?op=entries&limit=1&offset=1', $auth)['json']['entries'], []);
    eq(get($port, '/api.php?op=entries&status=voided', $auth)['json']['error'], 'bad_option');
    eq(get($port, '/api.php?op=entries&from=yesterday', $auth)['json']['error'], 'bad_date');
    eq(get($port, '/api.php?op=entries&company=co-b', $auth)['json']['total'], 0, 'the other company has no entries');
});

t('two companies: the company value picks the books', function () use ($port, $auth) {
    eq(array_column(get($port, '/api.php?op=accounts&company=co-b', $auth)['json']['accounts'], 'id'), ['b-cash']);
    eq(get($port, '/api.php?op=trial_balance&company=co-b', $auth)['json']['rows'], []);
    eq(get($port, '/api.php?op=entry&key=seed:1&company=co-b', $auth)['status'], 404, 'the other company entry is not visible');
    eq(get($port, '/api.php?op=accounts&company=nope', $auth)['json']['error'], 'unknown_company');
    $ids = array_column(get($port, '/api.php?op=companies', $auth)['json']['companies'], 'id');
    sort($ids);
    eq($ids, ['co-b', 'default']);
});

t('refusals: bad date, unknown op, and no write path (POST is refused)', function () use ($port, $auth) {
    $r = get($port, '/api.php?op=trial_balance&as_of=31-03-2026', $auth);
    eq([$r['status'], $r['json']['error']], [400, 'bad_date']);
    eq(get($port, '/api.php?op=record', $auth)['status'], 404);
    $r = get($port, '/api.php?op=accounts', $auth, 'POST', '{}');
    eq([$r['status'], $r['json']['error']], [405, 'read_only']);
    $src = (string) file_get_contents(__DIR__ . '/../src/WebApi.php');
    foreach (['->record(', '->reverse(', '->amend(', '->postDraft(', '->approve(', '->execute(', '->syncEntry(', 'importAll'] as $bad) {
        if (str_contains($src, $bad)) {
            throw new RuntimeException("WebApi calls $bad");
        }
    }
});

t('the page shell is served with a strict CSP, the footer and the lab styles', function () use ($port) {
    $r = get($port, '/');
    eq($r['status'], 200);
    if (!str_contains($r['type'], 'text/html')) {
        throw new RuntimeException('not html: ' . $r['type']);
    }
    foreach (["default-src 'none'", 'class="oss-foot"', 'https://github.com/fentonmartin/open-accounting-block', 'data-lang="id"', 'id="theme-btn"', 'cm:theme-key'] as $needle) {
        if (!str_contains($r['body'], $needle)) {
            throw new RuntimeException("page lacks $needle");
        }
    }
    foreach (['/assets/site.css' => 'text/css', '/assets/theme-init.js' => 'text/javascript', '/app.js' => 'text/javascript', '/fonts/inter-latin-var.woff2' => 'font/woff2'] as $path => $type) {
        $x = get($port, $path);
        eq([$x['status'], explode(';', $x['type'])[0]], [200, $type], $path);
    }
    $en = get($port, '/lang/en.json')['json'];
    $id = get($port, '/lang/id.json')['json'];
    eq(array_keys($en), array_keys($id), 'both languages have the same keys');
});

t('the static router exposes nothing else (no traversal, no database, no dotfiles)', function () use ($port, $file) {
    foreach (['/assets/..%2f..%2fREADME.md', '/ledger.sqlite', '/assets/.hidden', '/tests/bootstrap.php', '/assets/../../README.md'] as $path) {
        eq(get($port, $path)['status'], 404, $path);
    }
});

t('the sync handler works with a company set (OAB_SYNC_COMPANY)', function () use ($file) {
    [$p, $sp] = serve($file, ['OAB_SYNC_SECRET' => 'sync-s', 'OAB_SYNC_DB' => $file, 'OAB_SYNC_COMPANY' => 'co-b']);
    $r = get($sp, '/sync.php?op=changes', ['X-Sync-Secret: sync-s']);
    proc_terminate($p);
    eq($r['status'], 200, $r['body']);
    eq(array_column($r['json']['accounts'], 'id'), ['b-cash']);
});

[$wsrv, $wport] = serve($file, ['OAB_API_WRITE_TOKEN' => 'w-secret', 'OAB_API_DB' => $file]);
$wauth = ['Authorization: Bearer w-secret', 'Content-Type: application/json'];
function post(int $port, array $headers, array $body): array
{
    return get($port, '/write.php', $headers, 'POST', json_encode($body));
}

t('write side: off without its own token, and the read token does not open it', function () use ($offPort, $wport, $auth) {
    eq(post($offPort, ['Authorization: Bearer x'], ['op' => 'post_draft'])['json']['error'], 'write_off');
    $r = post($wport, $auth, ['op' => 'post_draft', 'id' => 'x']);
    eq([$r['status'], $r['json']['error']], [401, 'bad_token']);
    eq(get($wport, '/write.php', ['Authorization: Bearer w-secret'])['status'], 405);
});

t('write side: draft, post, reverse (reason required), amend (reason kept), two companies', function () use ($wport, $wauth, $port, $auth) {
    $lines = fn ($a) => [['account' => 'cash', 'debit' => $a, 'credit' => '0'], ['account' => 'rev', 'debit' => '0', 'credit' => $a]];
    $d = post($wport, $wauth, ['op' => 'save_draft', 'entry' => ['date' => '2026-02-01', 'memo' => 'd', 'status' => 'posted', 'lines' => $lines('5.00')]]);
    eq($d['status'], 200, $d['body']);
    $id = $d['json']['id'];
    eq(get($port, "/api.php?op=entry&id=$id", $auth)['json']['status'], 'draft', 'saved as a draft even if posted was asked');
    eq(post($wport, $wauth, ['op' => 'post_draft', 'id' => $id])['json']['status'], 'posted');
    eq(get($port, "/api.php?op=entry&id=$id", $auth)['json']['status'], 'posted');
    $r = post($wport, $wauth, ['op' => 'reverse', 'id' => $id]);
    eq([$r['status'], $r['json']['error']], [400, 'reason_required']);
    $a = post($wport, $wauth, ['op' => 'amend', 'id' => $id, 'reason' => 'typo', 'entry' => ['date' => '2026-02-01', 'memo' => 'fixed', 'lines' => $lines('6.00')]]);
    eq($a['status'], 200, $a['body']);
    eq(get($port, '/api.php?op=entry&id=' . $a['json']['id'], $auth)['json']['amend_reason'], 'typo');
    $r = post($wport, $wauth, ['op' => 'amend', 'id' => $id, 'reason' => '', 'entry' => ['lines' => []]]);
    eq($r['json']['error'], 'reason_required');
    $other = post($wport, $wauth, ['op' => 'post_draft', 'id' => $id, 'company' => 'co-b']);
    eq($other['json']['error'], 'unknown_entry', 'another company cannot touch it');
    $dd = post($wport, $wauth, ['op' => 'save_draft', 'entry' => ['date' => '2026-02-02', 'lines' => $lines('1.00')]])['json']['id'];
    eq(post($wport, $wauth, ['op' => 'discard_draft', 'id' => $dd])['json']['discarded'], true);
    eq(post($wport, $wauth, ['op' => 'nope'])['status'], 404);
});

t('advice: health in plain words, in two languages; export in three formats', function () use ($port, $auth) {
    $a = get($port, '/api.php?op=advice', $auth)['json'];
    eq([$a['light'], $a['healthy']], ['green', true]);
    $id = get($port, '/api.php?op=advice&lang=id', $auth)['json'];
    if ($id['summary'] === $a['summary']) {
        throw new RuntimeException('the Indonesian summary equals the English one');
    }
    eq(get($port, '/api.php?op=advice&lang=xx', $auth)['json']['error'], 'bad_option');
    $j = get($port, '/api.php?op=export&currency=IDR', $auth)['json'];
    eq([$j['format'], $j['document']['format'], count($j['document']['accounts'])], ['json', 'open-accounting-block', 2]);
    $c = get($port, '/api.php?op=export&format=csv', $auth)['json'];
    eq(array_keys($c['files']), ['accounts', 'entries', 'lines']);
    if (!str_contains(get($port, '/api.php?op=export&format=text&currency=IDR', $auth)['json']['text'], 'seed')) {
        throw new RuntimeException('the text export lacks the memo');
    }
    eq(get($port, '/api.php?op=export&format=pdf', $auth)['json']['error'], 'bad_option');
    eq(get($port, '/api.php?op=export&currency=idr', $auth)['json']['error'], 'bad_option');
    eq(get($port, '/api.php?op=export&company=co-b', $auth)['json']['document']['journals'], [], 'the other company has no entries');
});

t('import: a dry run by default writes nothing; dry_run false writes; JSON and CSV; refusals', function () use ($wport, $wauth, $port, $auth) {
    $doc = ['format' => 'open-accounting-block', 'version' => 1, 'currency' => 'XXX', 'accounts' => [
        ['id' => 'imp-a', 'code' => '9001', 'name' => 'Imported A', 'type' => 'asset'], ['id' => 'imp-b', 'code' => '9002', 'name' => 'Imported B', 'type' => 'income']],
        'journals' => [['key' => 'imp:1', 'date' => '2026-03-01', 'status' => 'posted', 'memo' => 'imp', 'lines' => [
            ['account' => 'imp-a', 'debit' => '7.00', 'credit' => '0'], ['account' => 'imp-b', 'debit' => '0', 'credit' => '7.00']]]]];
    $count = fn () => get($port, '/api.php?op=entries&text=imp%3A', $auth)['json']['total'];
    $r = post($wport, $wauth, ['op' => 'import', 'document' => $doc]);
    eq([$r['status'], $r['json']['dry_run']], [200, true], $r['body']);
    eq($count(), 0, 'the dry run wrote nothing');
    eq(post($wport, $wauth, ['op' => 'import', 'document' => $doc, 'dry_run' => false])['json']['dry_run'], false);
    eq($count(), 1);
    $again = post($wport, $wauth, ['op' => 'import', 'document' => $doc, 'dry_run' => false])['json'];
    eq($count(), 1, 'the same document twice does not duplicate');
    eq(post($wport, $wauth, ['op' => 'import', 'document' => ['format' => 'x']])['json']['error'], 'bad_document');
    eq(post($wport, $wauth, ['op' => 'import'])['json']['error'], 'bad_document');
    $csv = get($port, '/api.php?op=export&format=csv&company=co-b', $auth)['json']['files'];
    $r = post($wport, $wauth, ['op' => 'import', 'files' => $csv, 'company' => 'co-b']);
    eq([$r['status'], $r['json']['dry_run']], [200, true], $r['body']);
    eq(get($port, '/api.php?op=export&company=co-b', $auth)['json']['document']['journals'], []);
});

proc_terminate($wsrv);
proc_terminate($srv);
proc_terminate($off);
@unlink($file);
echo "\nweb: " . ($n - $failed) . " passed, $failed failed\n";
exit($failed ? 1 : 0);
