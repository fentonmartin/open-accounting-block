<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use PDO;

/**
 * Posting modes and the automation switch.
 *
 * For each kind of document the ledger is told to post by itself ("auto") or to keep the entry as a draft ("draft").
 * One switch turns all automatic posting off, and an optional baseline date keeps older documents out of the books.
 * The document layer asks policyFor() what to do with a new entry; the engine itself still accepts any explicit status.
 * A reversal of a posted entry is not governed by this: it always posts, or the correction would not take effect.
 */
final class PostingPolicy
{
    public const KINDS = ['sales', 'sale_returns', 'purchases', 'purchase_returns', 'payments', 'purchase_payments', 'sale_return_payments', 'purchase_return_payments', 'expenses', 'deposits', 'openings', 'transfers',
        'assets', 'asset_costs', 'asset_in_service', 'asset_payments', 'asset_openings', 'asset_disposals', 'asset_depreciation', 'bank_adjustments'];
    public const MODES = ['auto', 'draft'];

    /** The settings table is created by Companies::install(); every setting belongs to one company. */
    public function __construct(private PDO $db, private string $company = Companies::DEFAULT_ID)
    {
    }

    public function setMode(string $kind, string $mode): void
    {
        $this->kind($kind);
        if (!in_array($mode, self::MODES, true)) {
            throw new LedgerException('bad_mode', "posting mode must be auto or draft, got $mode");
        }
        $this->put('mode:' . $kind, $mode);
    }

    public function setAutomation(bool $enabled, ?string $baselineDate = null): void
    {
        if ($baselineDate !== null && !self::validDate($baselineDate)) {
            throw new LedgerException('bad_date', "baseline date must be YYYY-MM-DD, got $baselineDate");
        }
        $this->put('automation', $enabled ? 'on' : 'off');
        $this->put('baseline', $baselineDate);
    }

    /** @return string 'posted', 'draft' or 'skipped' (nothing is recorded) */
    public function policyFor(string $kind, string $date): string
    {
        $this->kind($kind);
        if (!self::validDate($date)) {
            throw new LedgerException('bad_date', "date must be YYYY-MM-DD, got $date");
        }
        if ($this->get('automation') === 'off') {
            return 'skipped';
        }
        $baseline = $this->get('baseline');
        if ($baseline !== null && $date < $baseline) {
            return 'skipped';
        }
        return $this->get('mode:' . $kind) === 'draft' ? 'draft' : 'posted';
    }

    private function kind(string $kind): void
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new LedgerException('unknown_kind', "unknown kind of document: $kind");
        }
    }

    private function put(string $name, ?string $value): void
    {
        $this->db->prepare('INSERT INTO settings (company_id, name, value) VALUES (?, ?, ?) ON CONFLICT(company_id, name) DO UPDATE SET value = excluded.value')->execute([$this->company, $name, $value]);
    }

    private function get(string $name): ?string
    {
        $s = $this->db->prepare('SELECT value FROM settings WHERE company_id = ? AND name = ?');
        $s->execute([$this->company, $name]);
        $v = $s->fetchColumn();
        return $v === false ? null : $v;
    }

    private static function validDate(string $s): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
