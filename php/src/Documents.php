<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * The document layer: makes the entries of one business document (a sale, a payment, ...) exactly the set it should
 * have now, and takes them back when the document is deleted.
 *
 * Example: a sale of 100.00 on 5 January is edited to 120.00 on 3 February. sync() reverses the old entry at 5 January
 * and posts the new one at 3 February. January shows no trace of the old figure, February shows 120.00, and the books
 * hold the full history. Calling sync() again with the same content changes nothing.
 *
 * Entry keys are kind:id:n, where n (1, 2, ...) tells apart the several entries one document makes. When an entry has
 * to be reposted its key gets a generation suffix (kind:id:n:g2, :g3, ...), because a key is never reused.
 * Posting modes and the automation switch of the company are respected: an entry may come out as a draft, or be skipped.
 */
final class Documents
{
    public function __construct(private Ledger $ledger)
    {
    }

    /**
     * Make the entries of the document exactly $entries. Each entry: date, lines[{account,debit,credit,memo?}], optional memo.
     * All or nothing: a refused entry leaves everything as it was.
     *
     * @return array{created:int,unchanged:int,replaced:int,reposted:int,reversed:int,discarded:int,skipped:int}
     */
    public function sync(string $kind, string $id, int $revision, array $entries): array
    {
        return $this->ledger->atomic(function () use ($kind, $id, $revision, $entries) {
            $r = self::emptyReport();
            $live = $this->live($kind, $id);
            $want = 0;
            foreach (array_values($entries) as $i => $e) {
                $n = $i + 1;
                $policy = $this->ledger->policyFor($kind, (string) ($e['date'] ?? ''));
                $current = $live[$n] ?? null;
                unset($live[$n]);
                if ($policy === 'skipped') {
                    $r['skipped']++;
                    if ($current !== null) {
                        $this->withdraw($current, $r);
                    }
                    continue;
                }
                $want++;
                $entry = array_merge($e, ['status' => $policy, 'source' => ['kind' => $kind, 'id' => $id, 'revision' => $revision]]);
                if ($current === null) {
                    $entry['key'] = $this->nextKey($kind, $id, $n);
                    $this->ledger->record($entry);
                    $r['created']++;
                    continue;
                }
                $entry['key'] = $current['key'];
                try {
                    $res = $this->ledger->record($entry)['result'];
                    $r[$res === 'replaced' ? 'replaced' : 'unchanged']++;
                } catch (LedgerException $x) {
                    if ($x->errorCode !== 'key_conflict') {
                        throw $x;
                    }
                    $this->ledger->reverse($current['id'], true);
                    $entry['key'] = $this->nextKey($kind, $id, $n);
                    $this->ledger->record($entry);
                    $r['reposted']++;
                }
            }
            foreach ($live as $current) {
                $this->withdraw($current, $r);
            }
            return $r;
        });
    }

    /** Take back everything the document produced: posted entries are reversed, drafts are discarded. Repeating it changes nothing. */
    public function delete(string $kind, string $id): array
    {
        return $this->ledger->atomic(function () use ($kind, $id) {
            $r = self::emptyReport();
            foreach ($this->live($kind, $id) as $current) {
                $this->withdraw($current, $r);
            }
            return $r;
        });
    }

    private function withdraw(array $entry, array &$r): void
    {
        if ($entry['status'] === 'draft') {
            $this->ledger->discardDraft($entry['id']);
            $r['discarded']++;
        } else {
            $this->ledger->reverse($entry['id'], true);
            $r['reversed']++;
        }
    }

    /** The entries of the document that count now (drafts and posted entries that are not reversed), by n. */
    private function live(string $kind, string $id): array
    {
        $out = [];
        foreach ($this->ledger->documentEntries($kind, $id) as $j) {
            if ($j['reversed']) {
                continue;
            }
            $out[$j['n']] = $j;
        }
        return $out;
    }

    /** kind:id:n for the first entry of that n, kind:id:n:g2 and so on after it has been reversed once or more. */
    private function nextKey(string $kind, string $id, int $n): string
    {
        $base = "$kind:$id:$n";
        $count = 0;
        foreach ($this->ledger->documentEntries($kind, $id) as $j) {
            if ($j['n'] === $n) {
                $count++;
            }
        }
        return $count === 0 ? $base : $base . ':g' . ($count + 1);
    }

    private static function emptyReport(): array
    {
        return ['created' => 0, 'unchanged' => 0, 'replaced' => 0, 'reposted' => 0, 'reversed' => 0, 'discarded' => 0, 'skipped' => 0];
    }
}
