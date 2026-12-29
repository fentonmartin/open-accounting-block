<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use PDO;

/**
 * Two-way sync of one company's books with another side (see spec/sync.md).
 *
 * Posted entries never change, so syncing is "send what the other side has not seen". The cursor is the sequence number
 * of the last entry scanned, a number that only grows. Every entry keeps the name of the side it came from (`origin`) and
 * changes() leaves out what the asking side originated, so nothing echoes back.
 *
 * apply() works entry by entry (each is atomic): a repeat is `unchanged`; an entry whose account (or the entry it
 * reverses) has not arrived yet waits in a pending list and is retried on the next apply; a posted entry that differs
 * under the same key is a `conflict` that stops the batch, and the rest is reported as `skipped`.
 */
final class Sync
{
    public function __construct(private Ledger $ledger, private PDO $db, private string $company)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS sync_pending (company_id TEXT NOT NULL, key TEXT NOT NULL, origin TEXT, payload TEXT NOT NULL, PRIMARY KEY (company_id, key))');
    }

    /**
     * Accounts and entries after a cursor. $for is the name of the asking side: entries it originated are left out.
     * With $limit the batch holds at most that many scanned entries; ask again with the returned cursor.
     *
     * @return array{cursor:string,accounts:list<array<string,mixed>>,journals:list<array<string,mixed>>,more:bool}
     */
    public function changes(?string $since = null, ?string $for = null, ?int $limit = null): array
    {
        if ($since !== null && $since !== '' && !ctype_digit($since)) {
            throw new LedgerException('bad_option', 'a cursor is a number from an earlier changes() call');
        }
        if ($limit !== null && $limit < 1) {
            throw new LedgerException('bad_option', 'limit must be at least 1');
        }
        $after = $since === null || $since === '' ? 0 : (int) $since;
        $rows = $this->ledger->journalsAfter($after, $limit === null ? null : $limit + 1);
        $more = $limit !== null && count($rows) > $limit;
        if ($more) {
            array_pop($rows);
        }
        $cursor = $after;
        $out = [];
        foreach ($rows as $r) {
            $cursor = $r['seq'];
            if ($for !== null && ($r['origin'] ?? null) === $for) {
                continue;
            }
            unset($r['seq']);
            $out[] = $r;
        }
        return ['cursor' => (string) $cursor, 'accounts' => $this->ledger->accountsForSync(), 'journals' => $out, 'more' => $more];
    }

    /**
     * Apply a batch: ['origin' => sender name, 'sender_is_host' => bool (wins ties), 'accounts' => [...], 'journals' => [...]].
     * With $dryRun nothing is written and the same report is returned.
     *
     * @return array{accounts:array<string,string>,journals:array<string,string>,pending:list<string>,resolved:list<string>,stopped:?string}
     */
    public function apply(array $batch, bool $dryRun = false): array
    {
        $origin = $batch['origin'] ?? null;
        if ($origin !== null && (!is_string($origin) || $origin === '')) {
            throw new LedgerException('bad_option', 'origin is a non-empty name');
        }
        foreach (['accounts', 'journals'] as $k) {
            if (isset($batch[$k]) && !is_array($batch[$k])) {
                throw new LedgerException('bad_document', "$k must be a list");
            }
        }
        if ($dryRun) {
            return $this->ledger->preview(fn () => $this->run($batch, $origin))['result'];
        }
        return $this->ledger->atomic(fn () => $this->run($batch, $origin));
    }

    /** The whole ledger as an exchange document. */
    public function snapshot(string $currency = 'XXX'): array
    {
        return $this->ledger->export($currency);
    }

    /** The structural health of the books, so a caller can refuse to sync a broken ledger. */
    public function health(): array
    {
        return $this->ledger->health();
    }

    /** Entries waiting for an account (or an entry) that has not arrived: keys, oldest first. */
    public function pending(): array
    {
        $st = $this->db->prepare('SELECT key FROM sync_pending WHERE company_id = ? ORDER BY rowid');
        $st->execute([$this->company]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    private function run(array $batch, ?string $origin): array
    {
        $report = ['accounts' => [], 'journals' => [], 'pending' => [], 'resolved' => [], 'stopped' => null];
        $senderWins = (bool) ($batch['sender_is_host'] ?? false);
        // accounts: parents first
        $todo = array_values($batch['accounts'] ?? []);
        $guard = count($todo) + 1;
        while ($todo && $guard-- > 0) {
            $next = [];
            foreach ($todo as $a) {
                $parent = $a['parent'] ?? null;
                $waits = false;
                if ($parent !== null) {
                    foreach ($todo as $o) {
                        if (($o['id'] ?? null) === $parent) {
                            $waits = true;
                        }
                    }
                }
                if ($waits) {
                    $next[] = $a;
                    continue;
                }
                try {
                    $report['accounts'][(string) ($a['id'] ?? '?')] = $this->ledger->syncAccount($a, $senderWins);
                } catch (LedgerException $e) {
                    $report['accounts'][(string) ($a['id'] ?? '?')] = 'rejected: ' . $e->errorCode;
                }
            }
            $todo = $next;
        }
        foreach ($todo as $a) {
            $report['accounts'][(string) ($a['id'] ?? '?')] = 'rejected: unknown_account';
        }
        // entries held back earlier go first, then the batch; an entry that reverses another goes after the rest
        $queue = [];
        foreach ($this->loadPending() as $key => $p) {
            $queue[] = ['fromPending' => true, 'origin' => $p['origin'], 'entry' => $p['entry']];
        }
        foreach ($batch['journals'] ?? [] as $j) {
            $queue[] = ['fromPending' => false, 'origin' => $origin, 'entry' => $j];
        }
        usort($queue, fn ($x, $y) => (int) (isset($x['entry']['reverses']) || isset($x['entry']['amends'])) <=> (int) (isset($y['entry']['reverses']) || isset($y['entry']['amends'])));
        foreach ($queue as $item) {
            $e = $item['entry'];
            $key = (string) ($e['key'] ?? '?');
            if ($report['stopped'] !== null) {
                if (!$item['fromPending']) {
                    $report['journals'][$key] = 'skipped';
                }
                continue;
            }
            try {
                $result = $this->ledger->syncEntry($e, $item['origin']);
            } catch (LedgerException $ex) {
                if ($ex->errorCode === 'key_conflict') {
                    $report['journals'][$key] = 'conflict';
                    $report['stopped'] = $key;
                    continue;
                }
                $report['journals'][$key] = 'rejected: ' . $ex->errorCode;
                if ($item['fromPending']) {
                    $this->dropPending($key);
                }
                continue;
            }
            if ($result === 'pending') {
                $this->savePending($key, $item['origin'], $e);
                $report['pending'][] = $key;
                if (!$item['fromPending']) {
                    $report['journals'][$key] = 'pending';
                }
                continue;
            }
            if ($item['fromPending']) {
                $this->dropPending($key);
                $report['resolved'][] = $key;
            }
            $report['journals'][$key] = $result;
        }
        return $report;
    }

    /** @return array<string,array{origin:?string,entry:array}> */
    private function loadPending(): array
    {
        $st = $this->db->prepare('SELECT key, origin, payload FROM sync_pending WHERE company_id = ? ORDER BY rowid');
        $st->execute([$this->company]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['key']] = ['origin' => $r['origin'], 'entry' => json_decode($r['payload'], true)];
        }
        return $out;
    }

    private function savePending(string $key, ?string $origin, array $entry): void
    {
        $this->db->prepare('INSERT OR REPLACE INTO sync_pending (company_id, key, origin, payload) VALUES (?,?,?,?)')
            ->execute([$this->company, $key, $origin, json_encode($entry, JSON_THROW_ON_ERROR)]);
    }

    private function dropPending(string $key): void
    {
        $this->db->prepare('DELETE FROM sync_pending WHERE company_id = ? AND key = ?')->execute([$this->company, $key]);
    }

    /**
     * The same four operations over HTTP, as a pure function so it can be tested without a server.
     * Off by default: with no secret configured every request is refused with 403. The secret is compared in constant time.
     *
     * @param array<string,string> $headers lower-case header names
     * @param array<string,string> $query
     * @return array{status:int,body:array}
     */
    public static function handle(Ledger|CompanyBooks $ledger, ?string $secret, string $method, array $headers, array $query, string $body): array
    {
        if ($secret === null || $secret === '') {
            return ['status' => 403, 'body' => ['error' => 'sync_off']];
        }
        $given = $headers['x-sync-secret'] ?? '';
        if (!hash_equals($secret, $given)) {
            return ['status' => 403, 'body' => ['error' => 'bad_secret']];
        }
        $sync = $ledger->sync();
        try {
            $op = $query['op'] ?? '';
            switch ($op) {
                case 'changes':
                    $limit = isset($query['limit']) && ctype_digit($query['limit']) ? (int) $query['limit'] : null;
                    return ['status' => 200, 'body' => $sync->changes($query['since'] ?? null, $query['for'] ?? null, $limit)];
                case 'apply':
                    if ($method !== 'POST') {
                        return ['status' => 405, 'body' => ['error' => 'post_required']];
                    }
                    $batch = json_decode($body, true);
                    if (!is_array($batch)) {
                        return ['status' => 400, 'body' => ['error' => 'bad_document']];
                    }
                    return ['status' => 200, 'body' => $sync->apply($batch, ($query['dry_run'] ?? '') === '1')];
                case 'snapshot':
                    return ['status' => 200, 'body' => $sync->snapshot($query['currency'] ?? 'XXX')];
                case 'health':
                    return ['status' => 200, 'body' => $sync->health()];
                default:
                    return ['status' => 404, 'body' => ['error' => 'unknown_op']];
            }
        } catch (LedgerException $e) {
            return ['status' => 400, 'body' => ['error' => $e->errorCode, 'message' => $e->getMessage()]];
        }
    }
}
