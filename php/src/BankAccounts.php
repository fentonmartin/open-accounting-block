<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use PDO;

/**
 * Bank and cash accounts, real or virtual, and the ledger account each one posts to.
 *
 * Example: the "Main bank" account is linked to ledger account 1020. A second link to 1020 is refused: two bank
 * accounts on one ledger account would mix their balances, and one bank account on two would split its entries from
 * its reports. A virtual account is a pocket inside a real one ("Tax savings" inside "Main bank"): it has its own
 * ledger account and its own balance.
 *
 * Rules:
 *  - a link needs an active asset account that accepts postings, has no engine role and is free (bad_link otherwise);
 *    linking an id again moves later postings to the new account, and old entries stay where they are;
 *  - adjust() sets a balance by posting the difference against a counter account (default: the "equity" role), writes
 *    the reason into the history, and refuses an empty reason (reason_required);
 *  - transfer() moves money between two linked accounts, with an optional difference (see Cash);
 *  - a balance that would go below zero is refused (negative_balance) unless the company's setting allows it.
 * Everything belongs to one company: the same bank id can exist in two companies.
 */
final class BankAccounts
{
    public function __construct(private PDO $db, private string $company, private Ledger $ledger)
    {
        $db->exec('CREATE TABLE IF NOT EXISTS bank_links (company_id TEXT NOT NULL, id TEXT NOT NULL, name TEXT, account TEXT NOT NULL, parent TEXT, PRIMARY KEY (company_id, id))');
        $db->exec('CREATE TABLE IF NOT EXISTS bank_adjustments (company_id TEXT NOT NULL, bank TEXT NOT NULL, n INTEGER NOT NULL, before_amount INTEGER NOT NULL, after_amount INTEGER NOT NULL, delta INTEGER NOT NULL, date TEXT NOT NULL, reason TEXT NOT NULL, counter TEXT, posted INTEGER NOT NULL, PRIMARY KEY (company_id, bank, n))');
    }

    /** Link a bank account to a ledger account: ['id' => 'main', 'account' => '1020', 'name' => ..., 'parent' => id of the real account (virtual only)]. */
    public function link(array $b): void
    {
        $id = self::text($b, 'id');
        $acc = self::text($b, 'account');
        $a = $this->ledger->accountInfo($acc) ?? throw new LedgerException('unknown_account', "unknown account $acc");
        if ($a['type'] !== 'asset') {
            throw new LedgerException('bad_link', 'a bank or cash account links to an asset account only');
        }
        if ((int) $a['active'] !== 1) {
            throw new LedgerException('bad_link', "account $acc is switched off");
        }
        if ((int) $a['posting'] !== 1) {
            throw new LedgerException('bad_link', "account $acc is a heading, not an account that takes postings");
        }
        if (($a['role'] ?? null) !== null && $a['role'] !== '') {
            throw new LedgerException('bad_link', "account $acc carries the role {$a['role']}; pick another");
        }
        $st = $this->db->prepare('SELECT id FROM bank_links WHERE company_id = ? AND account = ? AND id <> ?');
        $st->execute([$this->company, $acc, $id]);
        if ($st->fetchColumn() !== false) {
            throw new LedgerException('bad_link', "account $acc already belongs to another bank account");
        }
        $parent = $b['parent'] ?? null;
        if ($parent !== null) {
            $p = $this->row((string) $parent);
            if ($p['parent'] !== null) {
                throw new LedgerException('bad_link', 'a virtual account cannot sit inside another virtual account');
            }
            if ((string) $parent === $id) {
                throw new LedgerException('bad_link', 'an account cannot be its own parent');
            }
        }
        $own = $this->db->prepare('SELECT 1 FROM bank_links WHERE company_id = ? AND parent = ?');
        $own->execute([$this->company, $id]);
        if ($parent !== null && $own->fetchColumn() !== false) {
            throw new LedgerException('bad_link', 'a bank account with pockets cannot become a pocket');
        }
        $this->db->prepare('INSERT INTO bank_links (company_id, id, name, account, parent) VALUES (?, ?, ?, ?, ?) ON CONFLICT(company_id, id) DO UPDATE SET name = excluded.name, account = excluded.account, parent = excluded.parent')
            ->execute([$this->company, $id, $b['name'] ?? $id, $acc, $parent]);
    }

    /** @return list<array{id:string,name:string,account:string,parent:?string,virtual:bool,balance:string}> */
    public function accounts(?string $asOf = null): array
    {
        $st = $this->db->prepare('SELECT id FROM bank_links WHERE company_id = ? ORDER BY id');
        $st->execute([$this->company]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $r = $this->row($id);
            $out[] = ['id' => $r['id'], 'name' => $r['name'], 'account' => $r['account'], 'parent' => $r['parent'], 'virtual' => $r['parent'] !== null, 'balance' => Money::format($this->balanceOf($r['account'], $asOf))];
        }
        return $out;
    }

    /** The posted balance of one bank account, as a decimal string. */
    public function balance(string $id, ?string $asOf = null): string
    {
        return Money::format($this->balanceOf($this->row($id)['account'], $asOf));
    }

    /** Whether the balance of a bank account may go below zero in this company (default: no). */
    public function setAllowNegative(bool $allow): void
    {
        $this->db->prepare('INSERT INTO settings (company_id, name, value) VALUES (?, ?, ?) ON CONFLICT(company_id, name) DO UPDATE SET value = excluded.value')
            ->execute([$this->company, 'negative_balance', $allow ? 'on' : 'off']);
    }

    public function allowsNegative(): bool
    {
        $st = $this->db->prepare('SELECT value FROM settings WHERE company_id = ? AND name = ?');
        $st->execute([$this->company, 'negative_balance']);
        return $st->fetchColumn() === 'on';
    }

    /**
     * Set the balance of a bank account to $newBalance on $date by posting the difference. Options: counter (ledger
     * account, default the role "equity"), post (false = record the history only, no entry).
     *
     * @return array{before:string,after:string,delta:string,posted:bool,n:int}
     */
    public function adjust(string $id, string $newBalance, string $date, string $reason, array $options = []): array
    {
        $row = $this->row($id);
        if (trim($reason) === '') {
            throw new LedgerException('reason_required', 'a balance adjustment needs a reason');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new LedgerException('bad_date', 'an adjustment needs a date as YYYY-MM-DD');
        }
        $after = Money::parse($newBalance);
        if ($after < 0 && !$this->allowsNegative()) {
            throw new LedgerException('negative_balance', 'the balance would go below zero and the setting does not allow it');
        }
        $before = $this->balanceOf($row['account']);
        $delta = $after - $before;
        $post = ($options['post'] ?? true) !== false;
        return $this->ledger->atomic(function () use ($id, $row, $date, $reason, $options, $before, $after, $delta, $post) {
            $st = $this->db->prepare('SELECT COALESCE(MAX(n), 0) + 1 FROM bank_adjustments WHERE company_id = ? AND bank = ?');
            $st->execute([$this->company, $id]);
            $n = (int) $st->fetchColumn();
            $counter = null;
            if ($post && $delta !== 0) {
                $counter = $options['counter'] ?? ($this->ledger->accountByRole('equity')['id'] ?? throw new LedgerException('role_missing', 'no account has the role equity'));
                $debit = $delta > 0;
                $v = Money::format(abs($delta));
                $lines = [['account' => $row['account'], 'debit' => $debit ? $v : '0', 'credit' => $debit ? '0' : $v], ['account' => $counter, 'debit' => $debit ? '0' : $v, 'credit' => $debit ? $v : '0']];
                $this->ledger->documents()->sync('bank_adjustments', "$id:$n", 1, [['date' => $date, 'memo' => 'Balance adjustment: ' . $reason, 'lines' => $lines]]);
            }
            $this->db->prepare('INSERT INTO bank_adjustments (company_id, bank, n, before_amount, after_amount, delta, date, reason, counter, posted) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->company, $id, $n, $before, $after, $delta, $date, $reason, $counter, $post && $delta !== 0 ? 1 : 0]);
            return ['before' => Money::format($before), 'after' => Money::format($after), 'delta' => Money::format($delta), 'posted' => $post && $delta !== 0, 'n' => $n];
        });
    }

    /** @return list<array{n:int,date:string,before:string,after:string,delta:string,reason:string,posted:bool}> */
    public function adjustments(string $id): array
    {
        $this->row($id);
        $st = $this->db->prepare('SELECT * FROM bank_adjustments WHERE company_id = ? AND bank = ? ORDER BY n');
        $st->execute([$this->company, $id]);
        return array_map(fn ($r) => ['n' => (int) $r['n'], 'date' => $r['date'], 'before' => Money::format((int) $r['before_amount']), 'after' => Money::format((int) $r['after_amount']),
            'delta' => Money::format((int) $r['delta']), 'reason' => $r['reason'], 'posted' => (int) $r['posted'] === 1], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Move money between two linked bank accounts: ['id', 'from', 'to', 'amount', 'date', 'difference'?]. `amount`
     * leaves "from"; "to" receives amount plus the signed difference (see Cash). A new transfer that would overdraw
     * "from" is refused (negative_balance) unless the company allows it. Posting the same id again is a correction.
     *
     * @return array<string,int> the Documents::sync() report
     */
    public function transfer(array $t): array
    {
        $id = self::text($t, 'id');
        $from = $this->row(self::text($t, 'from'));
        $to = $this->row(self::text($t, 'to'));
        $doc = ['date' => $t['date'] ?? null, 'amount' => $t['amount'] ?? null, 'from' => $from['account'], 'to' => $to['account']];
        if (array_key_exists('difference', $t)) {
            $doc['difference'] = $t['difference'];
        }
        $entries = Cash::entries($this->ledger, 'transfer', $doc);
        return $this->ledger->atomic(function () use ($id, $from, $doc, $entries) {
            $isNew = $this->ledger->documentEntries('transfers', $id) === [];
            if ($isNew && $entries !== [] && !$this->allowsNegative() && $this->balanceOf($from['account']) - Money::parse($doc['amount']) < 0) {
                throw new LedgerException('negative_balance', "the transfer would take {$from['id']} below zero");
            }
            return $this->ledger->documents()->sync('transfers', $id, 1, $entries);
        });
    }

    private function row(string $id): array
    {
        $st = $this->db->prepare('SELECT * FROM bank_links WHERE company_id = ? AND id = ?');
        $st->execute([$this->company, $id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: throw new LedgerException('unknown_bank_account', "unknown bank account $id");
    }

    private function balanceOf(string $account, ?string $asOf = null): int
    {
        $st = $this->db->prepare("SELECT COALESCE(SUM(l.debit), 0) - COALESCE(SUM(l.credit), 0) FROM lines l JOIN journals j ON j.id = l.journal_id WHERE j.status = 'posted' AND j.company_id = ? AND l.account = ?" . ($asOf ? ' AND j.date <= ?' : ''));
        $st->execute($asOf ? [$this->company, $account, $asOf] : [$this->company, $account]);
        return (int) $st->fetchColumn();
    }

    private static function text(array $a, string $key): string
    {
        $v = $a[$key] ?? null;
        if (!is_string($v) || $v === '') {
            throw new LedgerException('bad_document', "a bank account needs $key");
        }
        return $v;
    }
}
