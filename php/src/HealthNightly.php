<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use PDO;

/**
 * Ledger health, part 4 (nightly): run the checks and keep a summary the dashboard can show. Writes nothing to the books.
 *
 * The host calls Ledger::healthNightly() from its scheduler, once a night. The summary holds when it ran, whether the
 * books are clean, and how many findings each check made. Findings of severity "info" are never counted as a problem.
 * Every run is kept (company, number, time), so a dashboard can also show the trend; last() reads the newest.
 *
 * Example: last night two entries did not balance: {ok: false, problems: 2, checks: {unbalanced: 2}}.
 */
final class HealthNightly
{
    public function __construct(private PDO $db, private string $company)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS health_summaries (company_id TEXT NOT NULL, n INTEGER NOT NULL, checked_at TEXT NOT NULL, ok INTEGER NOT NULL, problems INTEGER NOT NULL, checks TEXT NOT NULL, PRIMARY KEY (company_id, n))');
    }

    /**
     * Count the findings and store the summary. $at: when it ran, "YYYY-MM-DDTHH:MM:SS" (now, in UTC, when omitted).
     *
     * @param list<array<string,mixed>> $findings
     * @return array{checked_at:string,ok:bool,problems:int,checks:array<string,int>}
     */
    public function record(array $findings, ?string $at = null): array
    {
        $at ??= gmdate('Y-m-d\TH:i:s');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?(Z|[+-]\d{2}:\d{2})?$/', $at)) {
            throw new LedgerException('bad_date', "bad time $at");
        }
        $checks = [];
        foreach ($findings as $f) {
            if (($f['severity'] ?? '') !== 'info') {
                $checks[$f['check']] = ($checks[$f['check']] ?? 0) + 1;
            }
        }
        $problems = array_sum($checks);
        $st = $this->db->prepare('SELECT COALESCE(MAX(n), 0) + 1 FROM health_summaries WHERE company_id = ?');
        $st->execute([$this->company]);
        $n = (int) $st->fetchColumn();
        $this->db->prepare('INSERT INTO health_summaries (company_id, n, checked_at, ok, problems, checks) VALUES (?,?,?,?,?,?)')
            ->execute([$this->company, $n, $at, $problems === 0 ? 1 : 0, $problems, json_encode($checks)]);
        return ['checked_at' => $at, 'ok' => $problems === 0, 'problems' => $problems, 'checks' => $checks];
    }

    /** The newest summary, or null before the first run. @return ?array{checked_at:string,ok:bool,problems:int,checks:array<string,int>} */
    public function last(): ?array
    {
        $st = $this->db->prepare('SELECT checked_at, ok, problems, checks FROM health_summaries WHERE company_id = ? ORDER BY n DESC LIMIT 1');
        $st->execute([$this->company]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['checked_at' => $r['checked_at'], 'ok' => (bool) $r['ok'], 'problems' => (int) $r['problems'], 'checks' => json_decode($r['checks'], true)] : null;
    }
}
