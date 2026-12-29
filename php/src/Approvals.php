<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use PDO;

/**
 * The approval queue. An assistant PROPOSES an entry, a person DECIDES, and nothing reaches the books before that.
 *
 * Example. An assistant proposes "rent 500.00 on 1 March". The queue stores it as pending and writes the preview
 * itself ("Draft entry ... If posted: Rent +500.00, Cash -500.00"). A person approves; the entry then enters the books
 * as a draft, or posted when the approver chose to post.
 *
 *   pending --approve--> approved --execute--> executed | failed
 *      |--reject--> rejected
 *      |--expire--> expired
 *
 * Every move is ONE conditional update (`WHERE status = <the state we expect>`), so two approvers, or an approval racing
 * the expiry, cannot both win: the loser changes zero rows and gets not_pending. Approval also needs the proposal to be
 * unexpired at that moment, so a late approval fails even before expire() has run.
 *
 * The preview is built here from the validated entry, never taken from the caller or a model. A proposal is validated
 * when it is made (as if it were posted) and again when it runs, so a change in between (an account switched off)
 * makes it fail instead of posting something stale.
 *
 * Idempotency: the same key with the same content returns the same proposal; the same key with other content is
 * refused (key_conflict). The entry key inside the proposal is chosen by the queue, so an execute can never post twice.
 *
 * Times are "YYYY-MM-DDTHH:MM:SS" (UTC now when omitted), so they can be tested without waiting.
 */
final class Approvals
{
    public const STATES = ['pending', 'approved', 'rejected', 'expired', 'executed', 'failed'];
    public const DEFAULT_HOURS = 24;

    public function __construct(private PDO $db, private string $company, private Ledger $ledger)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS approvals (company_id TEXT NOT NULL, id TEXT NOT NULL, idem_key TEXT NOT NULL, content_hash TEXT NOT NULL, status TEXT NOT NULL, entry TEXT NOT NULL, preview TEXT NOT NULL, created_at TEXT NOT NULL, expires_at TEXT NOT NULL, decided_by TEXT, decided_at TEXT, note TEXT, post INTEGER NOT NULL DEFAULT 0, result_ref TEXT, error TEXT, PRIMARY KEY (company_id, id), UNIQUE (company_id, idem_key))');
    }

    /**
     * Make a proposal. $entry: date, lines, optional memo and reference (a key or status in it is ignored: the queue
     * sets both). Returns the proposal; `replayed` is true when the same key and content came before.
     *
     * @return array<string,mixed>
     */
    public function propose(string $key, array $entry, ?string $at = null, int $hours = self::DEFAULT_HOURS): array
    {
        if ($key === '') {
            throw new LedgerException('key_required', 'a proposal needs an idempotency key');
        }
        if ($hours < 1) {
            throw new LedgerException('bad_option', 'hours must be at least 1');
        }
        $at = self::time($at);
        unset($entry['key'], $entry['status'], $entry['id']);
        $hash = hash('sha256', json_encode(self::canonical($entry), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $old = $this->row('idem_key', $key);
        if ($old !== null) {
            if ($old['content_hash'] !== $hash) {
                throw new LedgerException('key_conflict', "proposal key $key was used with other content");
            }
            return $this->shape($old) + ['replayed' => true];
        }
        $n = (int) $this->scalar('SELECT COUNT(*) FROM approvals WHERE company_id = ?', [$this->company]) + 1;
        $id = 'ap' . $n;
        // Validate as if posted and read the effect; nothing is kept.
        $probe = $entry + ['key' => 'approval-probe:' . $id, 'status' => 'posted'];
        $p = $this->ledger->preview(fn () => $this->ledger->record($probe));
        $preview = $this->previewText($entry, $p['changes']);
        $expires = gmdate('Y-m-d\TH:i:s', strtotime($at . ' UTC') + $hours * 3600);
        $this->db->prepare('INSERT INTO approvals (company_id, id, idem_key, content_hash, status, entry, preview, created_at, expires_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$this->company, $id, $key, $hash, 'pending', json_encode($entry, JSON_UNESCAPED_UNICODE), $preview, $at, $expires]);
        return $this->shape($this->row('id', $id)) + ['replayed' => false];
    }

    /** Pending to approved. $post: the entry is posted when it runs (default: it enters as a draft). */
    public function approve(string $id, string $by, ?string $at = null, bool $post = false, ?string $note = null): array
    {
        $at = self::time($at);
        $n = $this->move($id, 'pending', ['status' => 'approved', 'decided_by' => $by, 'decided_at' => $at, 'note' => $note, 'post' => $post ? 1 : 0], 'expires_at > ?', [$at]);
        return $this->decided($id, $n);
    }

    /** Pending to rejected. */
    public function reject(string $id, string $by, ?string $at = null, ?string $note = null): array
    {
        $at = self::time($at);
        $n = $this->move($id, 'pending', ['status' => 'rejected', 'decided_by' => $by, 'decided_at' => $at, 'note' => $note]);
        return $this->decided($id, $n);
    }

    /** Every pending proposal past its time becomes expired. Returns how many. */
    public function expire(?string $at = null): int
    {
        $st = $this->db->prepare("UPDATE approvals SET status = 'expired' WHERE company_id = ? AND status = 'pending' AND expires_at <= ?");
        $st->execute([$this->company, self::time($at)]);
        return $st->rowCount();
    }

    /**
     * Approved to executed or failed. The entry is recorded (a draft, or posted when the approver chose to). If the
     * books refuse it now, nothing is kept and the proposal becomes failed with the reason. A proposal that is not
     * approved (or already ran) is refused with not_pending.
     */
    public function execute(string $id): array
    {
        $row = $this->row('id', $id) ?? throw new LedgerException('unknown_proposal', "unknown proposal $id");
        $nested = $this->db->inTransaction();
        $nested ? $this->db->exec('SAVEPOINT approval') : $this->db->beginTransaction();
        $claimed = false;
        try {
            $n = $this->move($id, 'approved', ['status' => 'executed']);
            if ($n !== 1) {
                throw new LedgerException('not_pending', "proposal $id is {$row['status']}, not approved");
            }
            $claimed = true;
            $entry = json_decode($row['entry'], true) + ['key' => 'approval:' . $id, 'status' => 'draft'];
            $r = $this->ledger->record($entry);
            if ((int) $row['post'] === 1) {
                $this->ledger->postDraft($r['id']);
            }
            $this->db->prepare('UPDATE approvals SET result_ref = ? WHERE company_id = ? AND id = ?')->execute([$r['id'], $this->company, $id]);
            $nested ? $this->db->exec('RELEASE approval') : $this->db->commit();
        } catch (\Throwable $t) {
            if ($nested) {
                $this->db->exec('ROLLBACK TO approval');
                $this->db->exec('RELEASE approval');
            } else {
                $this->db->rollBack();
            }
            if ($claimed && $t instanceof LedgerException) {
                $this->move($id, 'approved', ['status' => 'failed', 'error' => $t->errorCode . ': ' . $t->getMessage()]);
                return $this->shape($this->row('id', $id));
            }
            throw $t;
        }
        return $this->shape($this->row('id', $id));
    }

    /** One proposal. */
    public function get(string $id): array
    {
        return $this->shape($this->row('id', $id) ?? throw new LedgerException('unknown_proposal', "unknown proposal $id"));
    }

    /** Proposals of the company, oldest first, optionally only one status. @return list<array<string,mixed>> */
    public function all(?string $status = null): array
    {
        if ($status !== null && !in_array($status, self::STATES, true)) {
            throw new LedgerException('bad_option', "unknown status $status");
        }
        $st = $this->db->prepare('SELECT * FROM approvals WHERE company_id = ?' . ($status !== null ? ' AND status = ?' : '') . ' ORDER BY CAST(SUBSTR(id, 3) AS INTEGER)');
        $st->execute($status !== null ? [$this->company, $status] : [$this->company]);
        return array_map(fn ($r) => $this->shape($r), $st->fetchAll(PDO::FETCH_ASSOC));
    }

    // ------------------------------------------------------------------ inside

    /** @param array<string,mixed> $set */
    private function move(string $id, string $from, array $set, string $also = '1=1', array $alsoArgs = []): int
    {
        $cols = implode(', ', array_map(fn ($c) => "$c = ?", array_keys($set)));
        $st = $this->db->prepare("UPDATE approvals SET $cols WHERE company_id = ? AND id = ? AND status = ? AND $also");
        $st->execute([...array_values($set), $this->company, $id, $from, ...$alsoArgs]);
        return $st->rowCount();
    }

    private function decided(string $id, int $changed): array
    {
        $row = $this->row('id', $id) ?? throw new LedgerException('unknown_proposal', "unknown proposal $id");
        if ($changed !== 1) {
            throw new LedgerException('not_pending', "proposal $id is {$row['status']}, not pending");
        }
        return $this->shape($row);
    }

    private function row(string $col, string $value): ?array
    {
        $st = $this->db->prepare("SELECT * FROM approvals WHERE company_id = ? AND $col = ?");
        $st->execute([$this->company, $value]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function scalar(string $sql, array $args): mixed
    {
        $st = $this->db->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    }

    private function shape(array $r): array
    {
        return [
            'id' => $r['id'], 'key' => $r['idem_key'], 'status' => $r['status'], 'preview' => $r['preview'],
            'entry' => json_decode($r['entry'], true), 'created_at' => $r['created_at'], 'expires_at' => $r['expires_at'],
            'decided_by' => $r['decided_by'], 'decided_at' => $r['decided_at'], 'note' => $r['note'],
            'post' => (int) $r['post'] === 1, 'entry_id' => $r['result_ref'], 'error' => $r['error'],
        ];
    }

    /** The text an approver reads, built from the checked entry and its effect. */
    private function previewText(array $entry, array $changes): string
    {
        $n = count($entry['lines']);
        $text = "Entry dated {$entry['date']} with $n lines, kept as a draft unless the approver posts it.";
        if (isset($entry['memo']) && $entry['memo'] !== '') {
            $text .= ' Memo: ' . $entry['memo'] . '.';
        }
        $parts = [];
        foreach ($changes as $c) {
            $parts[] = ($c['effect'][0] === '-' ? '' : '+') . $c['effect'] . ' ' . $c['code'] . ' ' . $c['name'] . ' (' . $c['type'] . ')';
        }
        return $text . ' If posted: ' . ($parts ? implode('; ', $parts) : 'no change to any balance') . '.';
    }

    private static function time(?string $at): string
    {
        $at ??= gmdate('Y-m-d\TH:i:s');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $at) || strtotime($at . ' UTC') === false) {
            throw new LedgerException('bad_date', "bad time $at");
        }
        return $at;
    }

    private static function canonical(mixed $v): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        $v = array_map(fn ($x) => self::canonical($x), $v);
        if (!array_is_list($v)) {
            ksort($v);
        }
        return $v;
    }
}
