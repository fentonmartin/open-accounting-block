<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use PDO;

/**
 * Bank reconciliation: compare a bank statement with the entries posted on a bank account.
 *
 * Example: the statement shows a line "2026-05-02, -40.00". The books hold an entry dated 2026-05-01 that took 40.00
 * out of the same account. They match: same amount, dates within the window (3 days by default). When every line is
 * matched or ignored, finish() closes the statement and reports what is left over.
 *
 * Rules:
 *  - a statement belongs to one linked bank account (see BankAccounts); its lines carry a date, a signed amount
 *    (money in is positive) and optionally a description and a reference;
 *  - an entry counts for the bank account by its net effect there; entries that were reversed, and reversals, are
 *    left out; a line matches one entry and an entry one line, across all statements of the bank account;
 *  - autoMatch() takes open lines in date order and picks the unmatched entry with the same amount and the nearest
 *    date inside the window (ties: the earlier date, then the earlier key); it never guesses between amounts;
 *  - match() by hand needs the same amount too (bad_match otherwise); unmatch() frees a matched or ignored line;
 *  - finish() is refused while a line is still open (open_lines); a finished statement cannot change (statement_finished);
 *  - the difference report: bank movement (closing less opening) less the net of the matched entries. Zero means every
 *    movement in the books was confirmed by the bank. Ignored lines (bank movements the books lack) show up in it;
 *  - nothing here posts an entry or moves a balance.
 * Everything belongs to one company.
 */
final class Reconciliation
{
    public function __construct(private PDO $db, private string $company, private Ledger $ledger)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS recon_statements (company_id TEXT NOT NULL, id TEXT NOT NULL, bank TEXT NOT NULL, name TEXT, period_start TEXT NOT NULL, period_end TEXT NOT NULL, opening INTEGER NOT NULL, closing INTEGER NOT NULL, status TEXT NOT NULL, PRIMARY KEY (company_id, id))');
        $db->exec('CREATE TABLE IF NOT EXISTS recon_lines (company_id TEXT NOT NULL, statement TEXT NOT NULL, n INTEGER NOT NULL, date TEXT NOT NULL, description TEXT, reference TEXT, amount INTEGER NOT NULL, status TEXT NOT NULL, entry TEXT, PRIMARY KEY (company_id, statement, n))');
    }

    /**
     * Store a statement: ['id', 'bank', 'name'?, 'period_start', 'period_end', 'opening', 'closing', 'lines' => [['date', 'amount', 'description'?, 'reference'?]]].
     * A period that overlaps a finished statement of the same bank account is refused (statement_finished).
     */
    public function import(array $s): void
    {
        $id = self::text($s, 'id');
        $bank = self::text($s, 'bank');
        $this->ledger->bankAccounts()->balance($bank);
        $from = self::date($s['period_start'] ?? null);
        $to = self::date($s['period_end'] ?? null);
        if ($to < $from) {
            throw new LedgerException('bad_date', 'the period ends before it starts');
        }
        $opening = Money::parse((string) ($s['opening'] ?? ''));
        $closing = Money::parse((string) ($s['closing'] ?? ''));
        $lines = $s['lines'] ?? null;
        if (!is_array($lines) || $lines === []) {
            throw new LedgerException('bad_document', 'a statement needs at least one line');
        }
        $rows = [];
        foreach (array_values($lines) as $i => $ln) {
            $amount = Money::parse((string) ($ln['amount'] ?? ''));
            if ($amount === 0) {
                throw new LedgerException('bad_amount', 'a statement line cannot be zero');
            }
            $rows[] = [$i + 1, self::date($ln['date'] ?? null), isset($ln['description']) ? (string) $ln['description'] : null, isset($ln['reference']) ? (string) $ln['reference'] : null, $amount];
        }
        $this->ledger->atomic(function () use ($id, $bank, $s, $from, $to, $opening, $closing, $rows) {
            if ($this->find($id) !== null) {
                throw new LedgerException('bad_document', "statement $id exists already");
            }
            $st = $this->db->prepare("SELECT 1 FROM recon_statements WHERE company_id = ? AND bank = ? AND status = 'finished' AND period_start <= ? AND period_end >= ?");
            $st->execute([$this->company, $bank, $to, $from]);
            if ($st->fetchColumn() !== false) {
                throw new LedgerException('statement_finished', 'the period overlaps a statement that is finished for this bank account');
            }
            $this->db->prepare("INSERT INTO recon_statements (company_id, id, bank, name, period_start, period_end, opening, closing, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'open')")
                ->execute([$this->company, $id, $bank, $s['name'] ?? $id, $from, $to, $opening, $closing]);
            foreach ($rows as [$n, $date, $desc, $ref, $amount]) {
                $this->db->prepare("INSERT INTO recon_lines (company_id, statement, n, date, description, reference, amount, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'unmatched')")
                    ->execute([$this->company, $id, $n, $date, $desc, $ref, $amount]);
            }
        });
    }

    /**
     * Read a CSV statement (RFC 4180; columns date, description, amount, balance; a header row is allowed) and store it.
     * The opening balance is the first balance less the first amount, the closing balance the last balance, the period
     * runs from the earliest to the latest date. A balance that does not follow from the amounts is refused.
     */
    public function importCsv(string $id, string $bank, string $csv, ?string $name = null): void
    {
        $rows = self::parseCsv($csv);
        if ($rows !== [] && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($rows[0][0] ?? '')) !== 1) {
            array_shift($rows);
        }
        if ($rows === []) {
            throw new LedgerException('bad_document', 'the statement has no lines');
        }
        $lines = [];
        $dates = [];
        $running = null;
        $opening = null;
        foreach ($rows as $r) {
            if (count($r) < 4) {
                throw new LedgerException('bad_document', 'each line needs date, description, amount and balance');
            }
            $amount = Money::parse(trim($r[2]));
            $balance = Money::parse(trim($r[3]));
            if ($running === null) {
                $opening = $balance - $amount;
            } elseif ($running + $amount !== $balance) {
                throw new LedgerException('bad_document', 'a balance does not follow from the previous balance and the amount');
            }
            $running = $balance;
            $dates[] = self::date(trim($r[0]));
            $lines[] = ['date' => trim($r[0]), 'description' => $r[1], 'amount' => Money::format($amount)];
        }
        $this->import(['id' => $id, 'bank' => $bank, 'name' => $name ?? $id, 'period_start' => min($dates), 'period_end' => max($dates), 'opening' => Money::format((int) $opening), 'closing' => Money::format((int) $running), 'lines' => $lines]);
    }

    /**
     * Match open lines to entries by amount and date window. Option: window (days, default 3).
     *
     * @return int how many lines were matched
     */
    public function autoMatch(string $id, array $options = []): int
    {
        $window = $options['window'] ?? 3;
        if (!is_int($window) || $window < 0) {
            throw new LedgerException('bad_option', 'window is a number of days, zero or more');
        }
        return $this->ledger->atomic(function () use ($id, $window) {
            $s = $this->open($id);
            $free = $this->freeEntries($s['bank']);
            $st = $this->db->prepare("SELECT n, date, amount FROM recon_lines WHERE company_id = ? AND statement = ? AND status = 'unmatched' ORDER BY date, n");
            $st->execute([$this->company, $id]);
            $count = 0;
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $ln) {
                $best = null;
                $bestGap = null;
                foreach ($free as $k => $e) {
                    if ($e['net'] !== (int) $ln['amount']) {
                        continue;
                    }
                    $gap = abs((int) round((strtotime($e['date']) - strtotime($ln['date'])) / 86400));
                    if ($gap <= $window && ($best === null || $gap < $bestGap)) {
                        $best = $k;
                        $bestGap = $gap;
                    }
                }
                if ($best !== null) {
                    $this->setLine($id, (int) $ln['n'], 'matched', $free[$best]['key']);
                    unset($free[$best]);
                    $count++;
                }
            }
            return $count;
        });
    }

    /** Match line $n (from 1) to the entry with key $entryKey. Same amount needed. */
    public function match(string $id, int $n, string $entryKey): void
    {
        $this->ledger->atomic(function () use ($id, $n, $entryKey) {
            $s = $this->open($id);
            $ln = $this->line($id, $n);
            if ($ln['status'] !== 'unmatched') {
                throw new LedgerException('already_matched', "line $n is already {$ln['status']}");
            }
            $taken = $this->db->prepare("SELECT 1 FROM recon_lines WHERE company_id = ? AND entry = ? AND status = 'matched' AND statement IN (SELECT id FROM recon_statements WHERE company_id = ? AND bank = ?)");
            $taken->execute([$this->company, $entryKey, $this->company, $s['bank']]);
            if ($taken->fetchColumn() !== false) {
                throw new LedgerException('already_matched', "entry $entryKey is matched to another line");
            }
            $found = null;
            foreach ($this->entries($s['bank']) as $e) {
                if ($e['key'] === $entryKey) {
                    $found = $e;
                }
            }
            if ($found === null) {
                throw new LedgerException('bad_match', "entry $entryKey has no live effect on this bank account");
            }
            if ($found['net'] !== (int) $ln['amount']) {
                throw new LedgerException('bad_match', 'the entry and the line differ in amount');
            }
            $this->setLine($id, $n, 'matched', $entryKey);
        });
    }

    /** Free a matched or ignored line. */
    public function unmatch(string $id, int $n): void
    {
        $this->ledger->atomic(function () use ($id, $n) {
            $this->open($id);
            if ($this->line($id, $n)['status'] === 'unmatched') {
                throw new LedgerException('not_matched', "line $n is not matched or ignored");
            }
            $this->setLine($id, $n, 'unmatched', null);
        });
    }

    /** Mark a line as one the books do not need (a bank fee not yet booked, say). */
    public function ignore(string $id, int $n): void
    {
        $this->ledger->atomic(function () use ($id, $n) {
            $this->open($id);
            $ln = $this->line($id, $n);
            if ($ln['status'] !== 'unmatched') {
                throw new LedgerException('already_matched', "line $n is already {$ln['status']}");
            }
            $this->setLine($id, $n, 'ignored', null);
        });
    }

    /**
     * Close a statement. Refused while a line is open. Returns the difference report (see report()).
     *
     * @return array<string,mixed>
     */
    public function finish(string $id): array
    {
        return $this->ledger->atomic(function () use ($id) {
            $this->open($id);
            $st = $this->db->prepare("SELECT COUNT(*) FROM recon_lines WHERE company_id = ? AND statement = ? AND status = 'unmatched'");
            $st->execute([$this->company, $id]);
            if ((int) $st->fetchColumn() > 0) {
                throw new LedgerException('open_lines', 'some lines are neither matched nor ignored');
            }
            $this->db->prepare("UPDATE recon_statements SET status = 'finished' WHERE company_id = ? AND id = ?")->execute([$this->company, $id]);
            return $this->report($id);
        });
    }

    /**
     * The state of a statement: counts, lines, entries in the period that no line confirms (outstanding), and the
     * difference. difference = (closing less opening) less the net of matched entries, as a decimal string.
     *
     * @return array<string,mixed>
     */
    public function report(string $id): array
    {
        $s = $this->find($id) ?? throw new LedgerException('unknown_statement', "unknown statement $id");
        $st = $this->db->prepare('SELECT * FROM recon_lines WHERE company_id = ? AND statement = ? ORDER BY n');
        $st->execute([$this->company, $id]);
        $lines = [];
        $counts = ['matched' => 0, 'unmatched' => 0, 'ignored' => 0];
        $matchedKeys = [];
        $ignored = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $counts[$r['status']]++;
            $lines[] = ['n' => (int) $r['n'], 'date' => $r['date'], 'description' => $r['description'], 'reference' => $r['reference'], 'amount' => Money::format((int) $r['amount']), 'status' => $r['status'], 'entry' => $r['entry']];
            if ($r['status'] === 'matched') {
                $matchedKeys[$r['entry']] = true;
            } elseif ($r['status'] === 'ignored') {
                $ignored += (int) $r['amount'];
            }
        }
        $matchedNet = 0;
        $outstanding = [];
        $taken = $this->takenKeys($s['bank']);
        foreach ($this->entries($s['bank']) as $e) {
            if (isset($matchedKeys[$e['key']])) {
                $matchedNet += $e['net'];
            } elseif ($e['date'] >= $s['period_start'] && $e['date'] <= $s['period_end'] && !isset($taken[$e['key']])) {
                $outstanding[] = ['key' => $e['key'], 'date' => $e['date'], 'amount' => Money::format($e['net'])];
            }
        }
        return [
            'status' => $s['status'], 'opening' => Money::format((int) $s['opening']), 'closing' => Money::format((int) $s['closing']),
            'counts' => $counts, 'lines' => $lines, 'outstanding' => $outstanding,
            'matched_total' => Money::format($matchedNet), 'ignored_total' => Money::format($ignored),
            'difference' => Money::format((int) $s['closing'] - (int) $s['opening'] - $matchedNet),
        ];
    }

    // ------------------------------------------------------------------ helpers

    /** Entries with a live, non-zero effect on the bank's ledger account: key, date, net (millionths). */
    private function entries(string $bank): array
    {
        $account = null;
        foreach ($this->ledger->bankAccounts()->accounts() as $a) {
            if ($a['id'] === $bank) {
                $account = $a['account'];
            }
        }
        $st = $this->db->prepare("SELECT j.key, j.date, SUM(l.debit) - SUM(l.credit) AS net FROM journals j JOIN lines l ON l.journal_id = j.id
            WHERE j.company_id = ? AND j.status = 'posted' AND l.account = ? AND j.reverses IS NULL
              AND NOT EXISTS (SELECT 1 FROM journals r WHERE r.company_id = j.company_id AND r.reverses = j.id AND r.status = 'posted')
            GROUP BY j.id HAVING net <> 0 ORDER BY j.date, j.key");
        $st->execute([$this->company, $account]);
        return array_map(fn ($r) => ['key' => $r['key'], 'date' => $r['date'], 'net' => (int) $r['net']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string,true> keys matched on any statement of this bank account */
    private function takenKeys(string $bank): array
    {
        $st = $this->db->prepare("SELECT entry FROM recon_lines WHERE company_id = ? AND status = 'matched' AND statement IN (SELECT id FROM recon_statements WHERE company_id = ? AND bank = ?)");
        $st->execute([$this->company, $this->company, $bank]);
        return array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
    }

    private function freeEntries(string $bank): array
    {
        $taken = $this->takenKeys($bank);
        return array_values(array_filter($this->entries($bank), fn ($e) => !isset($taken[$e['key']])));
    }

    private function find(string $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM recon_statements WHERE company_id = ? AND id = ?');
        $st->execute([$this->company, $id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function open(string $id): array
    {
        $s = $this->find($id) ?? throw new LedgerException('unknown_statement', "unknown statement $id");
        if ($s['status'] === 'finished') {
            throw new LedgerException('statement_finished', "statement $id is finished and cannot change");
        }
        return $s;
    }

    private function line(string $id, int $n): array
    {
        $st = $this->db->prepare('SELECT * FROM recon_lines WHERE company_id = ? AND statement = ? AND n = ?');
        $st->execute([$this->company, $id, $n]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: throw new LedgerException('unknown_statement', "statement $id has no line $n");
    }

    private function setLine(string $id, int $n, string $status, ?string $entry): void
    {
        $this->db->prepare('UPDATE recon_lines SET status = ?, entry = ? WHERE company_id = ? AND statement = ? AND n = ?')->execute([$status, $entry, $this->company, $id, $n]);
    }

    private static function text(array $a, string $key): string
    {
        $v = $a[$key] ?? null;
        if (!is_string($v) || $v === '') {
            throw new LedgerException('bad_document', "a statement needs $key");
        }
        return $v;
    }

    private static function date(mixed $d): string
    {
        if (!is_string($d) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) !== 1 || strtotime($d) === false) {
            throw new LedgerException('bad_date', 'a date is written YYYY-MM-DD');
        }
        return $d;
    }

    /** @return list<list<string>> */
    private static function parseCsv(string $csv): array
    {
        $rows = [];
        $row = [];
        $cell = '';
        $quoted = false;
        $any = false;
        $len = strlen($csv);
        for ($i = 0; $i < $len; $i++) {
            $c = $csv[$i];
            if ($quoted) {
                if ($c === '"' && ($csv[$i + 1] ?? '') === '"') {
                    $cell .= '"';
                    $i++;
                } elseif ($c === '"') {
                    $quoted = false;
                } else {
                    $cell .= $c;
                }
                continue;
            }
            if ($c === '"' && $cell === '') {
                $quoted = true;
                $any = true;
            } elseif ($c === ',') {
                $row[] = $cell;
                $cell = '';
                $any = true;
            } elseif ($c === "\n" || $c === "\r") {
                if ($c === "\r" && ($csv[$i + 1] ?? '') === "\n") {
                    $i++;
                }
                if ($any || $cell !== '') {
                    $row[] = $cell;
                    $rows[] = $row;
                }
                $row = [];
                $cell = '';
                $any = false;
            } else {
                $cell .= $c;
                $any = true;
            }
        }
        if ($quoted) {
            throw new LedgerException('bad_document', 'a quoted CSV field is not closed');
        }
        if ($any || $cell !== '') {
            $row[] = $cell;
            $rows[] = $row;
        }
        return $rows;
    }
}
