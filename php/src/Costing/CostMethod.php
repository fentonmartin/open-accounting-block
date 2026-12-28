<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Costing;

use OpenAccountingBlock\Companies;
use OpenAccountingBlock\LedgerException;
use PDO;

/**
 * The cost method of one company: how the cost of what is sold is found.
 *
 *  - off      no cost is posted at all, and nothing already posted is rewritten;
 *  - manual   the cost the caller states for each product;
 *  - average  the moving average (MovingAverage), the default;
 *  - fifo     the oldest layers first (Fifo).
 *
 * The method decides how the cost is worked out, never what is posted: the cost entry is the same for every method
 * (debit cost of goods, credit inventory). Only "off" changes it, by leaving it out. Switching a method rewrites
 * no history: documents already posted keep the cost they had.
 * An empty or unknown stored value reads as "average".
 */
final class CostMethod
{
    public const METHODS = ['off', 'manual', 'average', 'fifo'];
    public const DEFAULT = 'average';

    public function __construct(private PDO $db, private string $company = Companies::DEFAULT_ID)
    {
    }

    public function set(string $method): void
    {
        if (!in_array($method, self::METHODS, true)) {
            throw new LedgerException('bad_mode', 'cost method must be one of ' . implode(', ', self::METHODS) . ", got $method");
        }
        $this->db->prepare('INSERT INTO settings (company_id, name, value) VALUES (?, ?, ?) ON CONFLICT(company_id, name) DO UPDATE SET value = excluded.value')
            ->execute([$this->company, 'cost_method', $method]);
    }

    public function current(): string
    {
        $s = $this->db->prepare('SELECT value FROM settings WHERE company_id = ? AND name = ?');
        $s->execute([$this->company, 'cost_method']);
        $v = $s->fetchColumn();
        return is_string($v) && in_array($v, self::METHODS, true) ? $v : self::DEFAULT;
    }

    /** Whether cost of goods is posted at all. */
    public function posts(): bool
    {
        return $this->current() !== 'off';
    }
}
