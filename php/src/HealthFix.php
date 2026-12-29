<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * Ledger health, part 4: one-step fixes. Each one finds the lines that a health finding points at and moves them with
 * Repair::reclassify, so the result is a visible correcting entry per original entry and running it twice does nothing.
 * Wrap a fix in Ledger::preview() to read its effect first.
 *
 * Example (header): "1000 Assets" is a header, yet 100.00 was posted to it. fixHeader() moves those lines to a
 * sub-account (the first posting child; when there is none, a new account "1000.1 Assets (general)" is created) and
 * the header reads zero again.
 *
 * Example (inventory): a rent payment of 10.00 was booked on the inventory account. fixInventory() moves that line to
 * the account that kind of document normally uses (here the expense account) and the inventory is right again.
 */
final class HealthFix
{
    /**
     * Move every live line posted on a header account to a posting sub-account of it.
     *
     * @param array{date?:string,reason?:string} $options
     * @return array{entries:list<string>,moved:int,skipped:int,to:?string,created:?string}
     */
    public static function fixHeader(Ledger $ledger, string $headerId, array $options = []): array
    {
        return $ledger->atomic(function () use ($ledger, $headerId, $options) {
            $doc = $ledger->export('XXX');
            $accounts = [];
            foreach ($doc['accounts'] as $a) {
                $accounts[$a['id']] = $a;
            }
            $h = $accounts[$headerId] ?? throw new LedgerException('unknown_account', "unknown account $headerId");
            $children = array_values(array_filter($accounts, fn ($a) => ($a['parent'] ?? null) === $headerId));
            if ($children === [] && $h['posting']) {
                throw new LedgerException('bad_option', "account {$h['code']} is a posting account, not a header");
            }
            $lines = self::liveLines($doc, fn ($account) => $account === $headerId, fn () => true);
            $out = ['entries' => [], 'moved' => 0, 'skipped' => 0, 'to' => null, 'created' => null];
            if ($lines === []) {
                return $out;
            }
            $target = null;
            foreach ($children as $c) {
                if ($c['posting'] && $c['active']) {
                    $target = $c['id'];
                    break;
                }
            }
            if ($target === null) {
                // A header that already holds postings cannot take a child (engine rule), so the new account sits beside it.
                $codes = array_column($accounts, 'code');
                for ($n = 1; in_array($h['code'] . '.' . $n, $codes, true); $n++) {
                }
                $target = $ledger->addAccount(['code' => $h['code'] . '.' . $n, 'name' => $h['name'] . ' (general)', 'type' => $h['type'],
                    'parent' => $h['parent'] ?? null, 'posting' => true]);
                $out['created'] = $target;
            }
            $r = Repair::reclassify($ledger, $lines, $target, ['reason' => $options['reason'] ?? 'lines moved off a header'] + $options);
            return ['to' => $target, 'created' => $out['created']] + $r;
        });
    }

    /**
     * Move stray inventory lines to the account their source kind normally uses (Health::INVENTORY_SUGGESTIONS).
     * Sources with no suggestion (a hand-made entry) or whose account does not exist are listed in `unresolved` and left alone.
     *
     * @param array{date?:string,reason?:string} $options
     * @return array{entries:list<string>,moved:int,skipped:int,unresolved:list<string>}
     */
    public static function fixInventory(Ledger $ledger, array $options = []): array
    {
        return $ledger->atomic(function () use ($ledger, $options) {
            $out = ['entries' => [], 'moved' => 0, 'skipped' => 0, 'unresolved' => []];
            $doc = $ledger->export('XXX');
            $inventory = [];
            foreach ($doc['accounts'] as $a) {
                if (($a['role'] ?? null) === 'inventory') {
                    $inventory[$a['id']] = true;
                }
            }
            foreach ($ledger->health(['inventory' => true])['findings'] as $f) {
                if ($f['check'] !== 'inventory_source') {
                    continue;
                }
                $source = (string) $f['subject'];
                $to = isset($f['suggested']) ? $ledger->accountByRole((string) $f['suggested']) : null;
                if ($to === null) {
                    $out['unresolved'][] = $source;
                    continue;
                }
                $lines = self::liveLines($doc, fn ($account) => isset($inventory[$account]), fn ($kind) => $kind === $source);
                $r = Repair::reclassify($ledger, $lines, $to['id'], ['reason' => $options['reason'] ?? 'stray inventory'] + $options);
                array_push($out['entries'], ...$r['entries']);
                $out['moved'] += $r['moved'];
                $out['skipped'] += $r['skipped'];
            }
            return $out;
        });
    }

    /**
     * Lines of live posted entries (not reversals, not reversed, not corrections) on accounts that pass $onAccount, whose
     * source kind passes $kindOk, as references for Repair::reclassify.
     *
     * @return list<array{entry:string,line:int}>
     */
    private static function liveLines(array $doc, callable $onAccount, callable $kindOk): array
    {
        $reversed = [];
        foreach ($doc['journals'] as $j) {
            if (isset($j['reverses'])) {
                $reversed[$j['reverses']] = true;
            }
        }
        $moved = [];
        foreach ($doc['journals'] as $j) {
            if (($j['source']['kind'] ?? '') === 'reclass' && $j['status'] === 'posted' && !isset($reversed[$j['id']])) {
                foreach ($j['lines'] as $l) {
                    if (preg_match('/^line (\d+)$/', (string) ($l['memo'] ?? ''), $m) === 1) {
                        $moved[$j['source']['id'] . ':' . $m[1]] = true;
                    }
                }
            }
        }
        $out = [];
        foreach ($doc['journals'] as $j) {
            $kind = $j['source']['kind'] ?? 'manual';
            if ($j['status'] !== 'posted' || isset($j['reverses']) || isset($reversed[$j['id']]) || $kind === 'reclass' || !$kindOk($kind)) {
                continue;
            }
            foreach ($j['lines'] as $i => $l) {
                if ($onAccount($l['account']) && !isset($moved[$j['id'] . ':' . ($i + 1)])) {
                    $out[] = ['entry' => $j['id'], 'line' => $i + 1];
                }
            }
        }
        return $out;
    }
}
