<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use OpenAccountingBlock\Storage\Driver;
use OpenAccountingBlock\Storage\Storage;
use PDO;

/**
 * The core ledger (stage 1): accounts, roles, journal entries, drafts, posting, reversal, amendment, idempotency by key,
 * trial balance, and the exchange format in and out. One SQLite file by default, MySQL/MariaDB optional (see Storage\Driver), no dependencies beyond PHP's PDO.
 *
 * Rules are those of spec/concepts.md. A posted entry is never edited or deleted. Every refusal is a LedgerException
 * whose errorCode is shared with the conformance cases in spec/conformance/.
 */
final class Ledger
{
    public const TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];
    /** Which account type may carry each engine role. */
    public const ROLE_TYPES = [
        'cash' => 'asset', 'receivable' => 'asset', 'inventory' => 'asset',
        'payable' => 'liability', 'tax_payable' => 'liability',
        'equity' => 'equity',
        'revenue' => 'income', 'returns' => 'income', 'shipping' => 'income',
        'cogs' => 'expense', 'expense' => 'expense',
        'ic_receivable' => 'asset', 'ic_payable' => 'liability',
        'transfer_gain' => 'income', 'transfer_loss' => 'expense',
        'fixed_asset' => 'asset', 'construction_in_progress' => 'asset', 'accumulated_depreciation' => 'asset',
        'depreciation_expense' => 'expense', 'asset_gain' => 'income', 'asset_loss' => 'expense',
    ];
    private const MANUAL = 'manual';

    private PDO $db;
    private PostingPolicy $policy;
    private ChartMaps $maps;
    private Consolidation $consolidation;
    private Rates $rates;
    private string $company = Companies::DEFAULT_ID;

    /** @param string|Driver $store a SQLite DSN (default: memory), a 'mysql:' DSN, or a ready Driver */
    public function __construct(string|Driver $store = 'sqlite::memory:')
    {
        $this->db = ($store instanceof Driver ? $store : Storage::fromDsn($store))->open();
        Companies::install($this->db);
        $this->policy = new PostingPolicy($this->db);
        $this->maps = new ChartMaps($this->db);
        $this->rates = new Rates($this->db);
        $this->consolidation = new Consolidation($this->db, $this->maps, $this->rates);
    }

    // ------------------------------------------------------------------ companies

    /** Add a company: ['id' => ..., 'name' => ..., 'currency' => 'IDR' (optional)]. A new ledger already has the company 'default'. */
    public function addCompany(array $company): string
    {
        return Companies::add($this->db, $company);
    }

    /** @return array<int,array{id:string,name:string,currency:?string,active:bool}> */
    public function companies(): array
    {
        return Companies::all($this->db);
    }

    /** The books of one company, with the same methods as this ledger. The methods on this object itself mean the company it is bound to ('default' unless made by company()). */
    public function company(string $id): CompanyBooks
    {
        if (!Companies::exists($this->db, $id)) {
            throw new LedgerException('unknown_company', "unknown company $id");
        }
        $scoped = clone $this;
        $scoped->company = $id;
        $scoped->policy = new PostingPolicy($this->db, $id);
        return new CompanyBooks($scoped, $id);
    }

    // ------------------------------------------------------------------ group chart and mapping

    /** Add an account to the group chart: ['code' => 'G-1000', 'name' => 'Cash', 'type' => 'asset']. The group chart belongs to the installation. */
    public function addGroupAccount(array $account): string
    {
        return $this->maps->addGroupAccount($account);
    }

    /** @return array<int,array{code:string,name:string,type:string}> */
    public function groupAccounts(): array
    {
        return $this->maps->groupAccounts();
    }

    /** Map (or remap) a company account to a group account in a named scheme. Same type only. Never changes an entry. */
    public function mapAccount(string $scheme, string $company, string $accountId, string $groupCode): void
    {
        $this->maps->map($scheme, $company, $accountId, $groupCode);
    }

    /** Coverage: accounts of the chosen companies that carry a posted balance but have no mapping in the scheme. */
    public function unmapped(string $scheme, array $companies): array
    {
        return $this->maps->unmapped($scheme, $companies);
    }

    /** Posted balances of the chosen companies, summed by group account in a scheme; 'unmapped' is the net of the rest. */
    public function groupBalances(string $scheme, array $companies, ?string $asOf = null): array
    {
        return $this->maps->groupBalances($scheme, $companies, $asOf);
    }

    /**
     * Store a translation rate: ['from' => 'USD', 'to' => 'IDR', 'kind' => 'closing'|'average'|'historical',
     * 'date' => 'YYYY-MM-DD', 'rate' => '15000.5']. One unit of from is rate units of to. The same from, to, kind and
     * date replaces the earlier rate. The rate table belongs to the installation. Refused with bad_option or bad_date.
     */
    public function setRate(array $rate): void
    {
        $this->rates->set($rate);
    }

    /** @return array<int,array{from:string,to:string,kind:string,date:string,rate:string}> */
    public function rates(): array
    {
        return $this->rates->all();
    }

    /**
     * The consolidated trial balance over several companies, grouped by the group chart of a scheme: one column per
     * company and a total per group account. Options: companies, scheme, as_of, unmapped (refuse|include|only),
     * types, branch, drill. Read only; it never writes to a company's books. Companies must share a currency, unless group_currency is given: then companies in other currencies are translated with the rate table (see setRate).
     */
    public function consolidatedTrialBalance(array $options): array
    {
        return $this->consolidation->trialBalance($options);
    }

    /**
     * Intercompany links whose two sides do not agree, or that are not matched at all. Each row: link, status
     * ('matched', 'one_sided' or 'mismatch'), difference (sum of the intercompany role lines, debit minus credit,
     * over the link) and amount per company. Posted entries only. See Consolidation::intercompanyCheck.
     *
     * @return array<int,array{link:string,status:string,difference:string,companies:array<string,string>}>
     */
    public function intercompanyCheck(array $companies, ?string $asOf = null): array
    {
        return $this->consolidation->intercompanyCheck($companies, $asOf);
    }

    // ------------------------------------------------------------------ posting modes

    /** Choose, for one kind of document, whether its entries post by themselves ('auto') or wait as drafts ('draft'). */
    public function setPostingMode(string $kind, string $mode): void
    {
        $this->policy->setMode($kind, $mode);
    }

    /** The automation switch, with an optional baseline date: documents dated before it are not recorded. */
    public function setAutomation(bool $enabled, ?string $baselineDate = null): void
    {
        $this->policy->setAutomation($enabled, $baselineDate);
    }

    /** What to do with a new entry of this kind and date: 'posted', 'draft' or 'skipped'. */
    public function policyFor(string $kind, string $date): string
    {
        return $this->policy->policyFor($kind, $date);
    }

    // ------------------------------------------------------------------ cost method

    /** Choose how the cost of what is sold is found: 'off', 'manual', 'average' (the default) or 'fifo'. Rewrites no history. */
    public function setCostMethod(string $method): void
    {
        (new Costing\CostMethod($this->db, $this->company))->set($method);
    }

    /** The cost method of this company; 'average' when none was chosen. */
    public function costMethod(): string
    {
        return (new Costing\CostMethod($this->db, $this->company))->current();
    }

    // ------------------------------------------------------------------ bank accounts

    /** Bank and cash accounts of this company and their ledger accounts (see BankAccounts). */
    public function bankAccounts(): BankAccounts
    {
        return new BankAccounts($this->db, $this->company, $this);
    }

    /** Bank reconciliation of this company (see Reconciliation). */
    public function reconciliation(): Reconciliation
    {
        return new Reconciliation($this->db, $this->company, $this);
    }

    /** The approval queue of this company (see Approvals). */
    public function approvals(): Approvals
    {
        return new Approvals($this->db, $this->company, $this);
    }

    // ------------------------------------------------------------------ accounts

    /** @param array{id?:string,code:string,name:string,type:string,posting?:bool,parent?:?string,role?:?string,active?:bool,tax_code?:?string} $a */
    public function addAccount(array $a): string
    {
        $id = $a['id'] ?? self::newId('a');
        foreach (['code', 'name', 'type'] as $k) {
            if (!isset($a[$k]) || !is_string($a[$k]) || $a[$k] === '') {
                throw new LedgerException('bad_account', "account needs a $k");
            }
        }
        if (!in_array($a['type'], self::TYPES, true)) {
            throw new LedgerException('bad_account', 'unknown account type ' . $a['type']);
        }
        if ($this->accountAny($id) !== null) {
            throw new LedgerException('duplicate_account', "account id $id already exists");
        }
        if ($this->scalar('SELECT 1 FROM accounts WHERE company_id = ? AND code = ?', [$this->company, $a['code']])) {
            throw new LedgerException('duplicate_account', "account code {$a['code']} already exists");
        }
        $parent = $a['parent'] ?? null;
        if ($parent !== null) {
            $p = $this->account($parent) ?? throw new LedgerException('unknown_account', "unknown parent $parent");
            if ($p['type'] !== $a['type']) {
                throw new LedgerException('type_mismatch', "a child must keep its parent's type ({$p['type']})");
            }
            if ($this->scalar('SELECT 1 FROM lines WHERE account = ?', [$parent])) {
                throw new LedgerException('has_postings', 'the parent already has postings and cannot become a header');
            }
        }
        $role = $a['role'] ?? null;
        $this->db->prepare('INSERT INTO accounts (id, company_id, code, name, type, posting, parent, role, active, tax_code, updated_at) VALUES (?,?,?,?,?,?,?,NULL,?,?,?)')
            ->execute([$id, $this->company, $a['code'], $a['name'], $a['type'], ($a['posting'] ?? true) ? 1 : 0, $parent, ($a['active'] ?? true) ? 1 : 0, $a['tax_code'] ?? null, self::now()]);
        if ($role !== null) {
            $this->setRole($id, $role);
        }
        return $id;
    }

    /** Give a role to one account. The role moves if another account held it; history stays where it was posted. */
    public function setRole(string $accountId, string $role): void
    {
        $acc = $this->account($accountId) ?? throw new LedgerException('unknown_account', "unknown account $accountId");
        $need = self::ROLE_TYPES[$role] ?? throw new LedgerException('unknown_role', "unknown role $role");
        if ($acc['type'] !== $need) {
            throw new LedgerException('type_mismatch', "role $role needs an account of type $need");
        }
        if (!$acc['posting'] || $this->isHeader($accountId)) {
            throw new LedgerException('header_account', 'a role needs a posting account');
        }
        $this->db->prepare('UPDATE accounts SET role = NULL WHERE company_id = ? AND role = ?')->execute([$this->company, $role]);
        $this->db->prepare('UPDATE accounts SET role = ?, updated_at = ? WHERE id = ?')->execute([$role, self::now(), $accountId]);
    }

    public function setActive(string $accountId, bool $active): void
    {
        $this->account($accountId) ?? throw new LedgerException('unknown_account', "unknown account $accountId");
        $this->db->prepare('UPDATE accounts SET active = ?, updated_at = ? WHERE id = ?')->execute([$active ? 1 : 0, self::now(), $accountId]);
    }

    /** Delete an account that nothing depends on. A role account, one with postings, or a header with children is refused. */
    public function deleteAccount(string $accountId): void
    {
        $this->account($accountId) ?? throw new LedgerException('unknown_account', "unknown account $accountId");
        if ($this->scalar('SELECT role FROM accounts WHERE id = ?', [$accountId]) !== null) {
            throw new LedgerException('role_protected', 'an account with a role cannot be deleted; give the role to another account first');
        }
        if ($this->scalar('SELECT 1 FROM lines WHERE account = ?', [$accountId])) {
            throw new LedgerException('has_postings', 'an account with postings cannot be deleted; switch it off instead');
        }
        if ($this->isHeader($accountId)) {
            throw new LedgerException('has_children', 'an account with children cannot be deleted');
        }
        $this->db->prepare('DELETE FROM accounts WHERE id = ?')->execute([$accountId]);
    }

    /** Change an account's type. Refused for a role account, for one with postings, and when it would split a parent and its children. */
    public function changeType(string $accountId, string $type): void
    {
        $acc = $this->account($accountId) ?? throw new LedgerException('unknown_account', "unknown account $accountId");
        if (!in_array($type, self::TYPES, true)) {
            throw new LedgerException('bad_account', "unknown account type $type");
        }
        if ($acc['type'] === $type) {
            return;
        }
        if ($acc['role'] !== null) {
            throw new LedgerException('role_protected', 'an account with a role keeps its type');
        }
        if ($this->scalar('SELECT 1 FROM lines WHERE account = ?', [$accountId])) {
            throw new LedgerException('has_postings', 'an account with postings keeps its type');
        }
        $parent = $acc['parent'] !== null ? $this->account($acc['parent']) : null;
        if (($parent !== null && $parent['type'] !== $type) || $this->scalar('SELECT 1 FROM accounts WHERE parent = ? AND type <> ?', [$accountId, $type])) {
            throw new LedgerException('type_mismatch', 'a parent and its children share one type');
        }
        $this->db->prepare('UPDATE accounts SET type = ?, updated_at = ? WHERE id = ?')->execute([$type, self::now(), $accountId]);
    }

    /**
     * Import a chart document (see php/data/charts/starter.json). Accounts are matched by code: one that exists is left
     * alone, so importing twice changes nothing. A role is given only when no account holds it yet.
     * Returns [code => 'created'|'unchanged'].
     */
    public function importChart(array $chart): array
    {
        if (!isset($chart['accounts']) || !is_array($chart['accounts'])) {
            throw new LedgerException('bad_chart', 'a chart needs a list of accounts');
        }
        return $this->tx(function () use ($chart) {
            $report = [];
            $idByCode = [];
            foreach ($chart['accounts'] as $a) {
                $code = $a['code'] ?? null;
                if (!is_string($code) || $code === '') {
                    throw new LedgerException('bad_chart', 'every chart account needs a code');
                }
                $existing = $this->scalar('SELECT id FROM accounts WHERE company_id = ? AND code = ?', [$this->company, $code]);
                if ($existing !== false && $existing !== null) {
                    $idByCode[$code] = (string) $existing;
                    $report[$code] = 'unchanged';
                    continue;
                }
                $parentCode = $a['parent'] ?? null;
                if ($parentCode !== null && !isset($idByCode[$parentCode])) {
                    throw new LedgerException('bad_chart', "parent $parentCode must come before its children");
                }
                $role = $a['role'] ?? null;
                $add = ['code' => $code, 'name' => $a['name'] ?? '', 'type' => $a['type'] ?? '', 'posting' => $a['posting'] ?? true,
                    'parent' => $parentCode !== null ? $idByCode[$parentCode] : null, 'id' => ($this->company === Companies::DEFAULT_ID ? 'std-' : 'std-' . $this->company . '-') . $code];
                if ($role !== null && $this->accountByRole($role) === null) {
                    $add['role'] = $role;
                }
                $idByCode[$code] = $this->addAccount($add);
                $report[$code] = 'created';
            }
            return $report;
        });
    }

    /**
     * Apply a localisation pack: {codes: {account code: tax-filing code}}. Accounts the ledger does not have are reported
     * 'missing' and skipped. Returns [code => 'applied'|'unchanged'|'missing'].
     */
    public function applyPack(array $pack): array
    {
        if (!isset($pack['codes']) || !is_array($pack['codes'])) {
            throw new LedgerException('bad_pack', 'a pack needs a codes map');
        }
        return $this->tx(function () use ($pack) {
            $report = [];
            foreach ($pack['codes'] as $code => $tax) {
                $code = (string) $code;
                if (!is_string($tax) || $tax === '') {
                    throw new LedgerException('bad_pack', "pack entry $code needs a tax code");
                }
                $st = $this->db->prepare('SELECT id, tax_code FROM accounts WHERE company_id = ? AND code = ?');
                $st->execute([$this->company, $code]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    $report[$code] = 'missing';
                } elseif ($row['tax_code'] === $tax) {
                    $report[$code] = 'unchanged';
                } else {
                    $this->db->prepare('UPDATE accounts SET tax_code = ?, updated_at = ? WHERE id = ?')->execute([$tax, self::now(), $row['id']]);
                    $report[$code] = 'applied';
                }
            }
            return $report;
        });
    }

    /** One account of this company as a row (with `active` 1 or 0), or null. */
    public function accountInfo(string $accountId): ?array
    {
        return $this->account($accountId);
    }

    public function hasAccount(string $accountId): bool
    {
        return $this->account($accountId) !== null;
    }

    /** The tax-filing code of an account, or null. */
    public function taxCode(string $accountId): ?string
    {
        return $this->account($accountId)['tax_code'] ?? null;
    }

    /** Load a bundled chart or pack file by name: dataFile('charts', 'starter'), dataFile('packs', 'id'). */
    public static function dataFile(string $kind, string $name): array
    {
        if (!in_array($kind, ['charts', 'packs'], true) || preg_match('/^[a-z0-9_-]+$/', $name) !== 1) {
            throw new LedgerException('bad_pack', 'unknown data file');
        }
        $path = __DIR__ . "/../data/$kind/$name.json";
        if (!is_file($path)) {
            throw new LedgerException('bad_pack', "no $kind file named $name");
        }
        return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    public function accountByRole(string $role): ?array
    {
        $r = $this->db->prepare('SELECT * FROM accounts WHERE company_id = ? AND role = ?');
        $r->execute([$this->company, $role]);
        return $r->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    // ------------------------------------------------------------------ entries

    /**
     * Record an entry, idempotently by `key`.
     *  - key unknown: created (a draft or posted entry, as asked).
     *  - key known, same content: unchanged.
     *  - key known, a draft: the draft is replaced (a document never leaves two drafts).
     *  - key known, posted, different content: refused with key_conflict. A posted entry never changes.
     *
     * @param array $e keys: key, date, lines[{account,debit,credit,memo?}], and optional id, status (default posted), memo, reference, source{kind,id,revision}, origin
     * @return array{result:string,id:string}
     */
    public function record(array $e): array
    {
        $e = $this->normalize($e);
        $this->check($e);
        return $this->tx(function () use ($e) {
            $old = $this->journalByKey($e['key']);
            if ($old === null) {
                return ['result' => 'created', 'id' => $this->insert($e)];
            }
            if ($this->sameContent($old, $e)) {
                return ['result' => 'unchanged', 'id' => $old['id']];
            }
            if ($old['status'] === 'posted') {
                throw new LedgerException('key_conflict', "entry {$e['key']} is posted and differs; post a correction instead");
            }
            $this->db->prepare('DELETE FROM lines WHERE journal_id = ?')->execute([$old['id']]);
            $this->db->prepare('DELETE FROM journals WHERE id = ?')->execute([$old['id']]);
            $e['id'] = $old['id'];
            return ['result' => 'replaced', 'id' => $this->insert($e)];
        });
    }

    /** Post a draft. Accounts are checked again: one may have been switched off, or become a header, since. */
    public function postDraft(string $id): void
    {
        $j = $this->journal($id) ?? throw new LedgerException('unknown_entry', "unknown entry $id");
        if ($j['status'] === 'posted') {
            return;
        }
        $this->check(array_merge($j, ['status' => 'posted']), true);
        $this->db->prepare("UPDATE journals SET status = 'posted', updated_at = ? WHERE id = ?")->execute([self::now(), $id]);
    }

    /**
     * Reverse a posted entry: every debit and credit swapped, at the original's own date, once.
     * A person reverses manual entries; an entry a document produced is reversed only by its document ($viaDocument).
     */
    public function reverse(string $id, bool $viaDocument = false): string
    {
        return $this->tx(function () use ($id, $viaDocument) {
            $j = $this->journal($id) ?? throw new LedgerException('unknown_entry', "unknown entry $id");
            if ($j['status'] !== 'posted') {
                throw new LedgerException('not_posted', 'only a posted entry can be reversed; delete or edit a draft instead');
            }
            if ($j['reverses'] !== null) {
                throw new LedgerException('is_reversal', 'a reversal cannot be reversed; post a new entry instead');
            }
            if ($this->reversalOf($id) !== null) {
                throw new LedgerException('already_reversed', "entry $id is already reversed");
            }
            $kind = $j['source']['kind'] ?? self::MANUAL;
            if (!$viaDocument && $kind !== self::MANUAL) {
                throw new LedgerException('document_entry', "an entry from a $kind is corrected on its document");
            }
            $lines = array_map(fn ($l) => ['account' => $l['account'], 'debit' => $l['credit'], 'credit' => $l['debit'], 'memo' => $l['memo']], $j['lines']);
            return $this->insert([
                'id' => self::newId('j'), 'key' => $j['key'] . ':reversal', 'date' => $j['date'], 'status' => 'posted',
                'memo' => 'Reversal of ' . $id, 'reference' => $j['reference'], 'source' => $j['source'],
                'reverses' => $id, 'amends' => null, 'amend_reason' => null, 'origin' => $j['origin'], 'link' => $j['link'], 'lines' => $lines,
            ]);
        });
    }

    /** Amend a posted manual entry: reverse it, post the corrected one, link both, and keep the reason. Returns the new entry's id. */
    public function amend(string $id, array $replacement, string $reason): string
    {
        if (trim($reason) === '') {
            throw new LedgerException('reason_required', 'an amendment needs a reason');
        }
        return $this->tx(function () use ($id, $replacement, $reason) {
            $old = $this->journal($id) ?? throw new LedgerException('unknown_entry', "unknown entry $id");
            if (($old['source']['kind'] ?? self::MANUAL) !== self::MANUAL) {
                throw new LedgerException('document_entry', 'an entry from a document is corrected on its document');
            }
            $this->reverse($id); // refuses a draft, a reversal, and an entry already reversed or amended
            $replacement['status'] = 'posted';
            $replacement['key'] = $replacement['key'] ?? ('manual:' . self::newId('x') . ':1');
            $replacement['source'] = $replacement['source'] ?? ['kind' => self::MANUAL, 'id' => $replacement['key'], 'revision' => 1];
            $replacement['amends'] = $id;
            $replacement['amend_reason'] = $reason;
            $e = $this->normalize($replacement);
            $this->check($e);
            return $this->insert($e);
        });
    }

    // ------------------------------------------------------------------ reads

    /** Trial balance of posted entries only, up to and including $asOf. Drafts never count. */
    public function trialBalance(?string $asOf = null, bool $includeZero = false): array
    {
        $sql = "SELECT a.code, a.name, a.type, SUM(l.debit) AS d, SUM(l.credit) AS c
                FROM lines l JOIN journals j ON j.id = l.journal_id JOIN accounts a ON a.id = l.account
                WHERE j.status = 'posted' AND j.company_id = ?" . ($asOf ? ' AND j.date <= ?' : '') . ' GROUP BY a.id ORDER BY a.code';
        $st = $this->db->prepare($sql);
        $st->execute($asOf ? [$this->company, $asOf] : [$this->company]);
        $rows = [];
        $td = 0;
        $tc = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = (int) $r['d'];
            $c = (int) $r['c'];
            $td = Money::add($td, $d);
            $tc = Money::add($tc, $c);
            $rows[] = ['code' => $r['code'], 'name' => $r['name'], 'type' => $r['type'],
                'debit' => Money::format($d), 'credit' => Money::format($c), 'balance' => Money::format($d - $c)];
        }
        if ($includeZero) {
            $have = array_column($rows, 'code');
            foreach ($this->reportTotals(null, $asOf, true) as $r) {
                if (!in_array($r['code'], $have, true) && $r['active']) {
                    $rows[] = ['code' => $r['code'], 'name' => $r['name'], 'type' => $r['type'], 'debit' => Money::format(0), 'credit' => Money::format(0), 'balance' => Money::format(0)];
                }
            }
            usort($rows, fn ($a, $b) => strcmp($a['code'], $b['code']));
        }
        return ['rows' => $rows, 'debit' => Money::format($td), 'credit' => Money::format($tc), 'balanced' => $td === $tc];
    }

    /**
     * Posted debit and credit totals per account for a period (dates inclusive, either may be null), with the account's
     * type and tax code. Accounts with no posted line are listed too, with zero totals. Used by the tax-filing report.
     *
     * @return list<array{code:string,type:string,tax_code:?string,debit:int,credit:int}>
     */
    public function periodTotals(?string $from, ?string $to): array
    {
        $sql = "SELECT a.code, a.type, a.tax_code,
                    COALESCE(SUM(CASE WHEN j.status = 'posted' AND (j.source_kind IS NULL OR j.source_kind <> 'year_close')" . ($from ? ' AND j.date >= ?' : '') . ($to ? ' AND j.date <= ?' : '') . " THEN l.debit END), 0) AS d,
                    COALESCE(SUM(CASE WHEN j.status = 'posted' AND (j.source_kind IS NULL OR j.source_kind <> 'year_close')" . ($from ? ' AND j.date >= ?' : '') . ($to ? ' AND j.date <= ?' : '') . " THEN l.credit END), 0) AS c
                FROM accounts a LEFT JOIN lines l ON l.account = a.id LEFT JOIN journals j ON j.id = l.journal_id
                WHERE a.company_id = ? AND a.posting = 1 GROUP BY a.id ORDER BY a.code";
        $args = array_merge($from ? [$from] : [], $to ? [$to] : [], $from ? [$from] : [], $to ? [$to] : [], [$this->company]);
        $st = $this->db->prepare($sql);
        $st->execute($args);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = ['code' => $r['code'], 'type' => $r['type'], 'tax_code' => $r['tax_code'], 'debit' => (int) $r['d'], 'credit' => (int) $r['c']];
        }
        return $rows;
    }

    /**
     * Posted debit and credit totals per posting account up to $to (and from $from when given), every account listed,
     * with name, type and active flag. Entries whose source kind is year_close are left out unless $withClose.
     *
     * @return list<array{code:string,name:string,type:string,active:bool,debit:int,credit:int}>
     */
    public function reportTotals(?string $from, ?string $to, bool $withClose): array
    {
        $on = "j.status = 'posted'" . ($from ? ' AND j.date >= ?' : '') . ($to ? ' AND j.date <= ?' : '')
            . ($withClose ? '' : " AND (j.source_kind IS NULL OR j.source_kind <> 'year_close')");
        $sql = "SELECT a.id, a.code, a.name, a.type, a.role, a.active, COALESCE(SUM(CASE WHEN $on THEN l.debit END), 0) AS d, COALESCE(SUM(CASE WHEN $on THEN l.credit END), 0) AS c
                FROM accounts a LEFT JOIN lines l ON l.account = a.id LEFT JOIN journals j ON j.id = l.journal_id
                WHERE a.company_id = ? AND a.posting = 1 GROUP BY a.id ORDER BY a.code";
        $range = array_merge($from ? [$from] : [], $to ? [$to] : []);
        $st = $this->db->prepare($sql);
        $st->execute(array_merge($range, $range, [$this->company]));
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = ['id' => $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'type' => $r['type'], 'role' => $r['role'], 'active' => (bool) $r['active'], 'debit' => (int) $r['d'], 'credit' => (int) $r['c']];
        }
        return $rows;
    }

    /**
     * Debit and credit per account of the posted entries a document produced, reversals included (so a withdrawn
     * entry nets to zero). Each row: account, code, type, role, debit, credit (millionths).
     *
     * @return list<array{account:string,code:string,type:string,role:?string,debit:int,credit:int}>
     */
    public function sourceTotals(string $kind, string $id): array
    {
        $st = $this->db->prepare("SELECT a.id, a.code, a.type, a.role, SUM(l.debit) AS d, SUM(l.credit) AS c FROM journals j JOIN lines l ON l.journal_id = j.id JOIN accounts a ON a.id = l.account
            WHERE j.company_id = ? AND j.status = 'posted' AND j.source_kind = ? AND j.source_id = ? GROUP BY a.id ORDER BY a.code");
        $st->execute([$this->company, $kind, $id]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['account' => $r['id'], 'code' => $r['code'], 'type' => $r['type'], 'role' => $r['role'], 'debit' => (int) $r['d'], 'credit' => (int) $r['c']];
        }
        return $out;
    }

    public function journal(string $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM journals WHERE company_id = ? AND id = ?');
        $st->execute([$this->company, $id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? $this->hydrate($r) : null;
    }

    /**
     * A page of entries, newest first, for a list screen. Filters (all optional): from, to (entry date, inclusive),
     * status (draft or posted), account (an account id used by a line), text (part of the memo or key). Each row carries
     * id, key, date, status, memo, debit total, credit total and whether a reversal exists.
     *
     * @param array<string,string> $filter
     * @return array{entries:list<array<string,mixed>>,total:int}
     */
    public function entries(array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $where = ['j.company_id = ?'];
        $args = [$this->company];
        if (($filter['from'] ?? '') !== '') {
            $where[] = 'j.date >= ?';
            $args[] = $filter['from'];
        }
        if (($filter['to'] ?? '') !== '') {
            $where[] = 'j.date <= ?';
            $args[] = $filter['to'];
        }
        if (($filter['status'] ?? '') !== '') {
            if (!in_array($filter['status'], ['draft', 'posted'], true)) {
                throw new LedgerException('bad_option', 'status must be draft or posted');
            }
            $where[] = 'j.status = ?';
            $args[] = $filter['status'];
        }
        if (($filter['account'] ?? '') !== '') {
            $where[] = 'EXISTS (SELECT 1 FROM lines l WHERE l.journal_id = j.id AND l.account = ?)';
            $args[] = $filter['account'];
        }
        if (($filter['text'] ?? '') !== '') {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filter['text']) . '%';
            $where[] = "(j.memo LIKE ? ESCAPE '!' OR j.key LIKE ? ESCAPE '!')";
            array_push($args, $like, $like);
        }
        $w = implode(' AND ', $where);
        $st = $this->db->prepare("SELECT COUNT(*) FROM journals j WHERE $w");
        $st->execute($args);
        $total = (int) $st->fetchColumn();
        $st = $this->db->prepare("SELECT j.* FROM journals j WHERE $w ORDER BY j.date DESC, j.seq DESC LIMIT " . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset));
        $st->execute($args);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $e = $this->hydrate($r);
            $d = 0;
            $c = 0;
            foreach ($e['lines'] as $l) {
                $d += $l['debit'];
                $c += $l['credit'];
            }
            $out[] = ['id' => $e['id'], 'key' => $e['key'], 'date' => $e['date'], 'status' => $e['status'], 'memo' => $e['memo'] ?? '',
                'debit' => Money::format($d), 'credit' => Money::format($c), 'reversed' => $this->reversalOf($e['id']) !== null];
        }
        return ['entries' => $out, 'total' => $total];
    }

    public function journalByKey(string $key): ?array
    {
        $st = $this->db->prepare('SELECT * FROM journals WHERE company_id = ? AND key = ?');
        $st->execute([$this->company, $key]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? $this->hydrate($r) : null;
    }

    /**
     * The entries one document produced (reversals not listed), oldest first: id, key, status, n (the entry's number
     * inside the document, read from its key) and whether it has been reversed.
     *
     * @return array<int,array{id:string,key:string,status:string,n:int,reversed:bool}>
     */
    public function documentEntries(string $kind, string $id): array
    {
        $st = $this->db->prepare('SELECT id, key, status FROM journals WHERE company_id = ? AND source_kind = ? AND source_id = ? AND reverses IS NULL ORDER BY seq');
        $st->execute([$this->company, $kind, $id]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (preg_match('/:(\d+)(?::g\d+)?$/', $r['key'], $m) !== 1) {
                continue;
            }
            $out[] = ['id' => $r['id'], 'key' => $r['key'], 'status' => $r['status'], 'n' => (int) $m[1], 'reversed' => $this->reversalOf($r['id']) !== null];
        }
        return $out;
    }

    /**
     * Read-only structural health check of the bound company (see Health). Option documents = [kind => [ids that still exist]]
     * switches on the check for postings left by deleted documents.
     *
     * @return array{ok:bool,findings:list<array<string,mixed>>}
     */
    public function health(array $options = []): array
    {
        return Health::scan($this->db, $this->company, $options);
    }

    /**
     * The health of the bound company in plain language (see HealthAdvice): runs Health::scan with the same options and
     * explains each check in $lang ('en' or 'id'). Read only.
     */
    public function advice(string $lang = 'en', array $options = []): array
    {
        return HealthAdvice::advise($this->health($options)['findings'], $lang);
    }

    /** The nightly run (see HealthNightly): scan, store the summary, return it. Writes nothing to the books. */
    public function healthNightly(array $options = [], ?string $at = null): array
    {
        return (new HealthNightly($this->db, $this->company))->record($this->health($options)['findings'], $at);
    }

    /** The newest nightly summary of the bound company, or null before the first run. */
    public function lastHealth(): ?array
    {
        return (new HealthNightly($this->db, $this->company))->last();
    }

    /**
     * Run a change and take it back: nothing it posts is kept. Returns what the change returned (result), how many entries it
     * posted (entries) and its effect per account (changes), net = debit minus credit and effect = the change in the account's
     * own balance (assets and expenses grow on the debit side, the rest on the credit side). A refusal is raised as usual.
     *
     * @return array{result:mixed,entries:int,changes:list<array{account:string,code:string,name:string,type:string,net:string,effect:string}>}
     */
    public function preview(callable $change): array
    {
        $nested = $this->db->inTransaction();
        $nested ? $this->db->exec('SAVEPOINT preview') : $this->db->beginTransaction();
        try {
            $after = (int) $this->scalar('SELECT COALESCE(MAX(seq), 0) FROM journals', []);
            $result = $change();
            $st = $this->db->prepare("SELECT a.id, a.code, a.name, a.type, SUM(l.debit) AS d, SUM(l.credit) AS c
                FROM lines l JOIN journals j ON j.id = l.journal_id JOIN accounts a ON a.id = l.account
                WHERE j.seq > ? AND j.status = 'posted' AND j.company_id = ? GROUP BY a.id ORDER BY a.code");
            $st->execute([$after, $this->company]);
            $changes = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $net = (int) $r['d'] - (int) $r['c'];
                if ($net === 0) {
                    continue;
                }
                $effect = in_array($r['type'], ['asset', 'expense'], true) ? $net : -$net;
                $changes[] = ['account' => $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'type' => $r['type'], 'net' => Money::format($net), 'effect' => Money::format($effect)];
            }
            $n = (int) $this->scalar("SELECT COUNT(*) FROM journals WHERE seq > ? AND status = 'posted' AND company_id = ?", [$after, $this->company]);
            return ['result' => $result, 'entries' => $n, 'changes' => $changes];
        } finally {
            if ($nested) {
                $this->db->exec('ROLLBACK TO preview');
                $this->db->exec('RELEASE preview');
            } else {
                $this->db->rollBack();
            }
        }
    }

    /**
     * Every entry a source (kind and id) produced, reversals not listed, oldest first: id, status, reversed. Unlike
     * documentEntries() it does not need the entry key to follow the document pattern, so it also finds old or foreign entries.
     *
     * @return list<array{id:string,status:string,reversed:bool}>
     */
    public function sourceEntries(string $kind, string $id): array
    {
        $st = $this->db->prepare('SELECT id, status FROM journals WHERE company_id = ? AND source_kind = ? AND source_id = ? AND reverses IS NULL ORDER BY seq');
        $st->execute([$this->company, $kind, $id]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['id' => $r['id'], 'status' => $r['status'], 'reversed' => $this->reversalOf($r['id']) !== null];
        }
        return $out;
    }

    /** Delete a draft that is no longer wanted. A posted entry is never deleted; it is reversed. */
    public function discardDraft(string $id): void
    {
        $j = $this->journal($id) ?? throw new LedgerException('unknown_entry', "unknown entry $id");
        if ($j['status'] !== 'draft') {
            throw new LedgerException('not_draft', 'only a draft can be discarded; reverse a posted entry instead');
        }
        $this->tx(function () use ($id) {
            $this->db->prepare('DELETE FROM lines WHERE journal_id = ?')->execute([$id]);
            $this->db->prepare('DELETE FROM journals WHERE id = ?')->execute([$id]);
        });
    }

    /** Run several steps as one: all of them take effect, or none does. */
    public function atomic(callable $fn): mixed
    {
        return $this->tx($fn);
    }

    /** The document layer of this company's books: sync() and delete() by document. */
    public function documents(): Documents
    {
        return new Documents($this);
    }

    // ------------------------------------------------------------------ exchange format

    /** The whole ledger as an exchange document (spec/exchange-format.md). */
    public function export(string $currency, array $meta = []): array
    {
        $accounts = [];
        foreach ($this->rows('SELECT * FROM accounts WHERE company_id = ? ORDER BY code') as $r) {
            $a = ['id' => $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'type' => $r['type'], 'posting' => (bool) $r['posting']];
            if ($r['parent'] !== null) {
                $a['parent'] = $r['parent'];
            }
            if ($r['role'] !== null) {
                $a['role'] = $r['role'];
            }
            $a['active'] = (bool) $r['active'];
            if ($r['tax_code'] !== null) {
                $a['tax_code'] = $r['tax_code'];
            }
            $accounts[] = $a;
        }
        $journals = [];
        foreach ($this->rows('SELECT * FROM journals WHERE company_id = ? ORDER BY seq') as $r) {
            $journals[] = $this->exportJournal($this->hydrate($r));
        }
        return ['format' => 'open-accounting-block', 'version' => 1, 'currency' => $currency,
            'meta' => $meta + ['generator' => 'open-accounting-block/php'], 'accounts' => $accounts, 'journals' => $journals];
    }

    /**
     * Import an exchange document. Accounts are matched by id, entries by key. With $dryRun nothing is written
     * and the same report is returned. Returns ['accounts'=>[id=>result], 'journals'=>[key=>result|error]].
     * A posted entry that differs from the one held under the same key is reported as a conflict, never merged.
     */
    public function import(array $doc, bool $dryRun = false): array
    {
        if (($doc['format'] ?? null) !== 'open-accounting-block' || ($doc['version'] ?? null) !== 1) {
            throw new LedgerException('bad_document', 'not an open-accounting-block version 1 document');
        }
        $report = ['accounts' => [], 'journals' => []];
        $run = function () use ($doc, &$report) {
            // parents before children
            $pending = $doc['accounts'] ?? [];
            $guard = count($pending) + 1;
            while ($pending && $guard-- > 0) {
                $next = [];
                foreach ($pending as $a) {
                    $parent = $a['parent'] ?? null;
                    if ($parent !== null && $this->account($parent) === null) {
                        $next[] = $a;
                        continue;
                    }
                    $report['accounts'][$a['id']] = $this->importAccount($a);
                }
                $pending = $next;
            }
            foreach ($pending as $a) {
                $report['accounts'][$a['id']] = 'rejected: unknown parent ' . ($a['parent'] ?? '');
            }
            // entries that reverse another go second, so their target exists
            $list = $doc['journals'] ?? [];
            usort($list, fn ($x, $y) => (int) isset($x['reverses']) <=> (int) isset($y['reverses']));
            foreach ($list as $j) {
                try {
                    if (isset($j['reverses'])) {
                        $target = $this->journal($j['reverses']);
                        $mirrorOk = $target !== null && $this->mirrors($target, $this->normalize($j));
                        if (!$mirrorOk) {
                            throw new LedgerException('bad_reversal', 'does not mirror ' . $j['reverses']);
                        }
                    }
                    $report['journals'][$j['key']] = $this->record($j)['result'];
                } catch (LedgerException $ex) {
                    $report['journals'][$j['key'] ?? '?'] = 'rejected: ' . $ex->errorCode;
                }
            }
        };
        if ($this->db->inTransaction()) {
            // part of a larger import (importAll): the caller owns the transaction
            $run();
            return $report;
        }
        $this->db->beginTransaction();
        try {
            $run();
            $dryRun ? $this->db->rollBack() : $this->db->commit();
        } catch (\Throwable $t) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $t;
        }
        return $report;
    }

    /**
     * The whole installation as one exchange document: every company (accounts and entries carry a `company` key),
     * the group chart, the mappings and the rate table. See spec/multi-company.md. A single company alone is
     * company($id)->export(), which is a plain single-company document.
     */
    public function exportAll(string $currency, array $meta = []): array
    {
        return Exchange::exportAll($this, $this->db, $this->maps, $this->rates, $currency, $meta);
    }

    /**
     * Import a document made by exportAll(). Companies are created when missing; accounts are matched by
     * (company, id) and entries by (company, key). A document without a `company` key anywhere goes into the
     * default company. With $dryRun nothing is written. Account and entry ids stay unique across the installation:
     * an id used by two companies is refused with bad_document.
     */
    public function importAll(array $doc, bool $dryRun = false): array
    {
        return Exchange::importAll($this, $this->db, $this->maps, $this->rates, $doc, $dryRun);
    }

    // ------------------------------------------------------------------ flat formats

    /**
     * This company's books as three CSV texts: ['accounts' => ..., 'entries' => ..., 'lines' => ...] (see Tables).
     * Drafts and reversals are included, like the JSON export.
     */
    public function exportCsv(): array
    {
        return Tables::csv($this->export('XXX'));
    }

    /**
     * Import the three CSV texts made by exportCsv() (or written by hand). Same matching, conflicts and report as
     * import(); a set that does not fit together is refused with bad_document before anything is written.
     */
    public function importCsv(array $files, bool $dryRun = false): array
    {
        return $this->import(Tables::document($files), $dryRun);
    }

    /** This company's books as plain text, dialect 1 (see Tables::text). Export only. */
    public function exportText(string $currency): string
    {
        return Tables::text($this->export($currency), $currency);
    }

    // ------------------------------------------------------------------ sync

    /** Two-way sync of the bound company's books (see Sync). */
    public function sync(): Sync
    {
        return new Sync($this, $this->db, $this->company);
    }

    /**
     * Entries after a cursor (a sequence number), oldest first, in exchange shape plus `seq`, `updated_at`.
     *
     * @return list<array<string,mixed>>
     */
    public function journalsAfter(int $after, ?int $limit = null): array
    {
        $st = $this->db->prepare('SELECT * FROM journals WHERE company_id = ? AND seq > ? ORDER BY seq' . ($limit !== null ? ' LIMIT ' . max(1, $limit) : ''));
        $st->execute([$this->company, $after]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = $this->exportJournal($this->hydrate($r)) + ['seq' => (int) $r['seq'], 'updated_at' => $r['updated_at']];
        }
        return $out;
    }

    /** Accounts in exchange shape plus `updated_at`. */
    public function accountsForSync(): array
    {
        $out = [];
        $times = [];
        foreach ($this->rows('SELECT id, updated_at FROM accounts WHERE company_id = ?') as $r) {
            $times[$r['id']] = $r['updated_at'];
        }
        foreach ($this->export('XXX')['accounts'] as $a) {
            $out[] = $a + ['updated_at' => $times[$a['id']] ?? null];
        }
        return $out;
    }

    /**
     * Apply one received account: created when new, unchanged when equal, otherwise the newer updated_at wins and a tie goes
     * to the sender when $senderWins. A type change on an account with postings is rejected.
     */
    public function syncAccount(array $a, bool $senderWins): string
    {
        $cur = $this->account($a['id'] ?? '');
        if ($cur !== null) {
            $mine = $this->scalar('SELECT updated_at FROM accounts WHERE id = ?', [$a['id']]);
            $theirs = $a['updated_at'] ?? null;
            $wins = $theirs !== null && $mine !== null ? ($theirs > $mine || ($theirs === $mine && $senderWins)) : $senderWins;
            if (!$wins) {
                return 'unchanged';
            }
        }
        unset($a['updated_at']);
        return $this->importAccount($a);
    }

    /**
     * Apply one received entry. Returns the record() result, or 'pending' when an account, or the entry it reverses or amends,
     * has not arrived. A draft older than the one held is left alone. A posted entry that differs under its key is key_conflict.
     */
    public function syncEntry(array $e, ?string $origin): string
    {
        unset($e['seq']);
        $theirs = $e['updated_at'] ?? null;
        unset($e['updated_at']);
        $e['origin'] = $e['origin'] ?? $origin;
        foreach (['reverses', 'amends'] as $k) {
            if (isset($e[$k]) && $this->journal($e[$k]) === null) {
                return 'pending';
            }
        }
        foreach ($e['lines'] ?? [] as $l) {
            if (!is_string($l['account'] ?? null) || $this->accountAny($l['account']) === null) {
                return 'pending';
            }
        }
        $held = isset($e['key']) && is_string($e['key']) ? $this->journalByKey($e['key']) : null;
        if ($held !== null && $held['status'] === 'draft' && ($e['status'] ?? 'posted') === 'draft' && $theirs !== null) {
            $mine = $this->scalar('SELECT updated_at FROM journals WHERE id = ?', [$held['id']]);
            if ($mine !== null && $theirs < $mine) {
                return 'unchanged';
            }
        }
        if (isset($e['reverses'])) {
            $target = $this->journal($e['reverses']);
            if (!$this->mirrors($target, $this->normalize($e))) {
                throw new LedgerException('bad_document', 'does not mirror ' . $e['reverses']);
            }
        }
        return $this->record($e)['result'];
    }

    // ------------------------------------------------------------------ internals

    private function importAccount(array $a): string
    {
        $cur = $this->account($a['id']);
        if ($cur === null) {
            $this->addAccount($a);
            return 'created';
        }
        $same = $cur['code'] === $a['code'] && $cur['name'] === $a['name'] && $cur['type'] === $a['type']
            && $cur['posting'] === (bool) ($a['posting'] ?? true) && $cur['parent'] === ($a['parent'] ?? null)
            && $cur['active'] === (bool) ($a['active'] ?? true) && $cur['role'] === ($a['role'] ?? null);
        if ($same) {
            return 'unchanged';
        }
        if ($cur['type'] !== $a['type'] && $this->scalar('SELECT 1 FROM lines WHERE account = ?', [$a['id']])) {
            return 'rejected: type_mismatch';
        }
        $this->db->prepare('UPDATE accounts SET code = ?, name = ?, type = ?, posting = ?, parent = ?, active = ?, updated_at = ? WHERE id = ?')
            ->execute([$a['code'], $a['name'], $a['type'], ($a['posting'] ?? true) ? 1 : 0, $a['parent'] ?? null, ($a['active'] ?? true) ? 1 : 0, self::now(), $a['id']]);
        if (($a['role'] ?? null) !== null && $cur['role'] !== $a['role']) {
            $this->setRole($a['id'], $a['role']);
        }
        return 'replaced';
    }

    private function exportJournal(array $j): array
    {
        $o = ['id' => $j['id'], 'key' => $j['key'], 'date' => $j['date'], 'status' => $j['status']];
        foreach (['memo', 'reference'] as $k) {
            if ($j[$k] !== null) {
                $o[$k] = $j[$k];
            }
        }
        if ($j['source'] !== null) {
            $o['source'] = $j['source'];
        }
        foreach (['reverses', 'amends', 'amend_reason', 'origin', 'link'] as $k) {
            if (($j[$k] ?? null) !== null) {
                $o[$k] = $j[$k];
            }
        }
        $o['lines'] = array_map(function ($l) {
            $x = ['account' => $l['account'], 'debit' => Money::format($l['debit']), 'credit' => Money::format($l['credit'])];
            if ($l['memo'] !== null) {
                $x['memo'] = $l['memo'];
            }
            return $x;
        }, $j['lines']);
        return $o;
    }

    /** Fill defaults and parse amounts to millionths. */
    private function normalize(array $e): array
    {
        $e['id'] = $e['id'] ?? self::newId('j');
        $e['status'] = $e['status'] ?? 'posted';
        $e += ['memo' => null, 'reference' => null, 'source' => null, 'reverses' => null, 'amends' => null, 'amend_reason' => null, 'origin' => null, 'link' => null];
        if ($e['link'] !== null && (!is_string($e['link']) || $e['link'] === '')) {
            throw new LedgerException('bad_option', 'an intercompany link is a non-empty string');
        }
        if (!isset($e['lines']) || !is_array($e['lines'])) {
            $e['lines'] = [];
        }
        $lines = [];
        foreach ($e['lines'] as $l) {
            if (isset($l['debit']) && is_int($l['debit']) && isset($l['credit']) && is_int($l['credit']) && !empty($l['_parsed'])) {
                $lines[] = $l;
                continue;
            }
            $lines[] = ['account' => $l['account'] ?? null, 'debit' => Money::parse($l['debit'] ?? null), 'credit' => Money::parse($l['credit'] ?? null), 'memo' => $l['memo'] ?? null, '_parsed' => true];
        }
        $e['lines'] = $lines;
        return $e;
    }

    /** Refuse anything that would make the books wrong. $posting re-checks a draft being posted. */
    private function check(array $e, bool $posting = false): void
    {
        if (!isset($e['key']) || !is_string($e['key']) || $e['key'] === '') {
            throw new LedgerException('key_required', 'an entry needs an idempotency key');
        }
        if (!self::validDate($e['date'] ?? null)) {
            throw new LedgerException('bad_date', 'date must be a real date, YYYY-MM-DD');
        }
        if (!in_array($e['status'], ['draft', 'posted'], true)) {
            throw new LedgerException('bad_status', 'status must be draft or posted');
        }
        if (count($e['lines']) < 2) {
            throw new LedgerException('too_few_lines', 'an entry needs at least two lines');
        }
        $d = 0;
        $c = 0;
        foreach ($e['lines'] as $l) {
            $acc = is_string($l['account']) ? $this->accountAny($l['account']) : null;
            if ($acc === null) {
                throw new LedgerException('unknown_account', 'unknown account ' . json_encode($l['account']));
            }
            if ($acc['company_id'] !== $this->company) {
                throw new LedgerException('cross_company', 'account ' . $acc['code'] . ' belongs to another company; an entry stays inside one company');
            }
            if ($l['debit'] < 0 || $l['credit'] < 0) {
                throw new LedgerException('bad_amount', 'amounts cannot be negative; use the other side');
            }
            if (($l['debit'] === 0) === ($l['credit'] === 0)) {
                throw new LedgerException('two_sided', 'exactly one of debit and credit must be non-zero');
            }
            if ($e['status'] === 'posted') {
                if ((!$acc['posting'] || $this->isHeader($acc['id'])) && !(!empty($l['_undo']) && ($e['source']['kind'] ?? null) === 'reclass')) {
                    throw new LedgerException('header_account', "{$acc['code']} is a header account and cannot be posted to");
                }
                if (!$acc['active']) {
                    throw new LedgerException('inactive_account', "{$acc['code']} is inactive");
                }
            }
            $d = Money::add($d, $l['debit']);
            $c = Money::add($c, $l['credit']);
        }
        if ($d !== $c) {
            throw new LedgerException('unbalanced', 'entry does not balance: debit ' . Money::format($d) . ', credit ' . Money::format($c));
        }
    }

    private function insert(array $e): string
    {
        $now = self::now();
        $this->db->prepare('INSERT INTO journals (company_id, id, key, date, status, memo, reference, source_kind, source_id, source_revision, reverses, amends, amend_reason, origin, link, created_at, updated_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([
            $this->company, $e['id'], $e['key'], $e['date'], $e['status'], $e['memo'], $e['reference'],
            $e['source']['kind'] ?? null, isset($e['source']['id']) ? (string) $e['source']['id'] : null, $e['source']['revision'] ?? null,
            $e['reverses'], $e['amends'], $e['amend_reason'], $e['origin'], $e['link'], $now, $now,
        ]);
        $ins = $this->db->prepare('INSERT INTO lines (journal_id, n, account, debit, credit, memo) VALUES (?,?,?,?,?,?)');
        foreach ($e['lines'] as $n => $l) {
            $ins->execute([$e['id'], $n, $l['account'], $l['debit'], $l['credit'], $l['memo'] ?? null]);
        }
        return $e['id'];
    }

    private function hydrate(array $r): array
    {
        $st = $this->db->prepare('SELECT account, debit, credit, memo FROM lines WHERE journal_id = ? ORDER BY n');
        $st->execute([$r['id']]);
        $lines = array_map(fn ($l) => ['account' => $l['account'], 'debit' => (int) $l['debit'], 'credit' => (int) $l['credit'], 'memo' => $l['memo'], '_parsed' => true], $st->fetchAll(PDO::FETCH_ASSOC));
        $source = $r['source_kind'] !== null ? ['kind' => $r['source_kind'], 'id' => $r['source_id'], 'revision' => $r['source_revision'] !== null ? (int) $r['source_revision'] : null] : null;
        if ($source !== null && $source['revision'] === null) {
            unset($source['revision']);
        }
        return ['id' => $r['id'], 'key' => $r['key'], 'date' => $r['date'], 'status' => $r['status'], 'memo' => $r['memo'], 'reference' => $r['reference'],
            'source' => $source, 'reverses' => $r['reverses'], 'amends' => $r['amends'], 'amend_reason' => $r['amend_reason'], 'origin' => $r['origin'], 'link' => $r['link'] ?? null, 'lines' => $lines];
    }

    private function sameContent(array $old, array $new): bool
    {
        $strip = fn (array $e) => [
            $e['date'], $e['status'], $e['memo'], $e['reverses'], $e['amends'], $e['link'] ?? null,
            array_map(fn ($l) => [$l['account'], $l['debit'], $l['credit']], $e['lines']),
        ];
        return $strip($old) === $strip($new);
    }

    private function mirrors(array $target, array $rev): bool
    {
        $net = function (array $e, int $sign) {
            $m = [];
            foreach ($e['lines'] as $l) {
                $m[$l['account']] = ($m[$l['account']] ?? 0) + $sign * ($l['debit'] - $l['credit']);
            }
            return array_filter($m, fn ($v) => $v !== 0);
        };
        $a = $net($target, -1);
        $b = $net($rev, 1);
        ksort($a);
        ksort($b);
        return $a === $b;
    }

    /** The id of the entry that reverses this one, or null. */
    public function reversalOf(string $id): ?string
    {
        $v = $this->scalar('SELECT id FROM journals WHERE reverses = ?', [$id]);
        return $v === false || $v === null ? null : (string) $v;
    }

    private function isHeader(string $accountId): bool
    {
        return (bool) $this->scalar('SELECT 1 FROM accounts WHERE parent = ?', [$accountId]);
    }

    /** An account of the bound company, or null (an account of another company counts as unknown). */
    private function account(string $id): ?array
    {
        $r = $this->accountAny($id);
        return $r !== null && $r['company_id'] === $this->company ? $r : null;
    }

    /** An account of any company, or null. */
    private function accountAny(string $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM accounts WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        $r['posting'] = (bool) $r['posting'];
        $r['active'] = (bool) $r['active'];
        return $r;
    }

    private function rows(string $sql): array
    {
        $st = $this->db->prepare($sql);
        $st->execute([$this->company]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private function scalar(string $sql, array $args): mixed
    {
        $st = $this->db->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    }

    private function tx(callable $fn): mixed
    {
        if ($this->db->inTransaction()) {
            return $fn();
        }
        $this->db->beginTransaction();
        try {
            $r = $fn();
            $this->db->commit();
            return $r;
        } catch (\Throwable $t) {
            $this->db->rollBack();
            throw $t;
        }
    }

    private static function validDate(mixed $s): bool
    {
        if (!is_string($s) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) !== 1) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $s));
        return checkdate($m, $d, $y);
    }

    private static function newId(string $p): string
    {
        return $p . '-' . bin2hex(random_bytes(6));
    }

    private static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }
}
