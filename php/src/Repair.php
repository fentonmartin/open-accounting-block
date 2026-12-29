<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * Ledger health, part 3: repairs. A repair never edits or deletes anything. A wrong posting is answered by a new, visible
 * entry dated like the posting it corrects, so the period it was wrongly in nets to zero and the right account carries it.
 *
 * Example: income of 100.00 was booked on "Sales" in January but belongs on "Other income". reclassify() posts a January
 * entry that takes 100.00 off Sales and puts it on Other income. January now reads right, and the trail shows both entries.
 * Run it twice and the second run does nothing.
 *
 * To read the effect before confirming, wrap the repair in Ledger::preview(): it runs, reports the effect per account and
 * is taken back. Recalculating a sale's cost (the third repair kind) is Sale::recalculate(), which previews the same way.
 */
final class Repair
{
    /**
     * Move lines of posted entries to another account. One correcting entry per original entry, dated as the original
     * (or option date). A line already moved, or already on that account, is skipped.
     *
     * @param list<array{entry:string,line:int}> $lines line is the position inside the entry, starting at 1
     * @param array{date?:string,reason?:string} $options
     * @return array{entries:list<string>,moved:int,skipped:int}
     */
    public static function reclassify(Ledger $ledger, array $lines, string $to, array $options = []): array
    {
        $byEntry = [];
        foreach ($lines as $ref) {
            if (!is_array($ref) || !isset($ref['entry'], $ref['line']) || !is_string($ref['entry']) || !is_int($ref['line'])) {
                throw new LedgerException('bad_option', 'each line is {entry, line}: the entry id and the line position from 1');
            }
            $byEntry[$ref['entry']][$ref['line']] = true;
        }
        return $ledger->atomic(function () use ($ledger, $byEntry, $to, $options) {
            $out = ['entries' => [], 'moved' => 0, 'skipped' => 0];
            foreach ($byEntry as $entryId => $positions) {
                $j = $ledger->journal($entryId) ?? throw new LedgerException('unknown_entry', "unknown entry $entryId");
                if ($j['status'] !== 'posted') {
                    throw new LedgerException('not_posted', 'only a posted entry is reclassified; change a draft directly');
                }
                $done = self::alreadyMoved($ledger, $entryId);
                $new = [];
                ksort($positions);
                foreach (array_keys($positions) as $pos) {
                    if ($pos < 1 || $pos > count($j['lines'])) {
                        throw new LedgerException('bad_option', "entry $entryId has no line $pos");
                    }
                    $l = $j['lines'][$pos - 1];
                    if ($l['account'] === $to || isset($done[$pos])) {
                        $out['skipped']++;
                        continue;
                    }
                    $memo = 'line ' . $pos;
                    $new[] = ['account' => $l['account'], 'debit' => $l['credit'], 'credit' => $l['debit'], 'memo' => $memo, '_parsed' => true, '_undo' => true];
                    $new[] = ['account' => $to, 'debit' => $l['debit'], 'credit' => $l['credit'], 'memo' => $memo, '_parsed' => true];
                    $out['moved']++;
                }
                if ($new === []) {
                    continue;
                }
                $n = count($ledger->sourceEntries('reclass', $entryId)) + 1;
                $why = trim((string) ($options['reason'] ?? ''));
                $r = $ledger->record([
                    'key' => "reclass:$entryId:$n", 'date' => $options['date'] ?? $j['date'],
                    'memo' => 'Correction: ' . ($why !== '' ? $why . ' - ' : '') . 'entry ' . $entryId,
                    'source' => ['kind' => 'reclass', 'id' => $entryId, 'revision' => 1], 'lines' => $new,
                ]);
                $out['entries'][] = $r['id'];
            }
            return $out;
        });
    }

    /**
     * Reverse what a deleted document left standing: each posted entry of the source that is not reversed yet is reversed at
     * its own date; a draft is discarded. Repeating it changes nothing.
     *
     * @return array{reversed:int,discarded:int}
     */
    public static function reverse(Ledger $ledger, string $kind, string $id): array
    {
        if (!in_array($kind, PostingPolicy::KINDS, true)) {
            throw new LedgerException('unknown_kind', "unknown kind of document: $kind");
        }
        return $ledger->atomic(function () use ($ledger, $kind, $id) {
            $out = ['reversed' => 0, 'discarded' => 0];
            foreach ($ledger->sourceEntries($kind, $id) as $e) {
                if ($e['status'] === 'draft') {
                    $ledger->discardDraft($e['id']);
                    $out['discarded']++;
                } elseif (!$e['reversed']) {
                    $ledger->reverse($e['id'], true);
                    $out['reversed']++;
                }
            }
            return $out;
        });
    }

    /** Positions of the lines of an entry that an earlier reclassification already moved (not undone by a reversal). @return array<int,true> */
    private static function alreadyMoved(Ledger $ledger, string $entryId): array
    {
        $moved = [];
        foreach ($ledger->sourceEntries('reclass', $entryId) as $e) {
            if ($e['reversed'] || $e['status'] !== 'posted') {
                continue;
            }
            foreach ($ledger->journal($e['id'])['lines'] as $l) {
                if (preg_match('/^line (\d+)$/', (string) $l['memo'], $m) === 1) {
                    $moved[(int) $m[1]] = true;
                }
            }
        }
        return $moved;
    }
}
