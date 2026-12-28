<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * The sale adapter: turns a plain sale, or a sale return, into the entries the document layer should hold.
 *
 * Example: a sale of 2,220,000.00 that contains 200,000.00 tax and 20,000.00 shipping gives two entries.
 * The first puts the whole total into revenue (receivable 2,220,000.00 against revenue 2,220,000.00). The second moves
 * the tax and the shipping out of revenue (revenue 220,000.00 against tax payable 200,000.00 and shipping 20,000.00).
 * Revenue keeps the rest. A return does the reverse, with returns instead of revenue.
 *
 * Input is a plain array, no host schema: date, total, optional tax, optional shipping, optional lines (each may carry
 * a tax). The tax is the document tax plus the tax of the lines. Tax and shipping are never more than the total:
 * tax is capped at the total, shipping at what is left, so revenue is never negative. Accounts are found by role in the
 * given books (a Ledger or CompanyBooks). The entries have no key: pass them to Documents::sync(), which numbers them.
 *
 * Cost of goods: when the sale carries status "completed" and a cost greater than zero, a further entry debits cost of
 * goods and credits inventory for that cost. The cost is supplied by the caller (the cost engine is separate). A pending
 * sale still posts its revenue but no cost. A return with status "received" puts the cost back: inventory debited, cost
 * of goods credited. The cost entry is part of the same document, so an edit, a status change or a delete reverses it
 * with the rest. A missing status or cost means no cost entry.
 */
final class Sale
{
    /** @return list<array{date:string,memo:string,lines:list<array<string,string>>}> */
    public static function entries(Ledger|CompanyBooks $books, array $sale): array
    {
        [$date, $total, $tax, $ship] = self::read($sale);
        $cost = self::cost($books, $sale, 'completed');
        if ($total === 0) {
            return [];
        }
        $ar = self::account($books, 'receivable');
        $rev = self::account($books, 'revenue');
        $out = [['date' => $date, 'memo' => 'Sale, whole total to revenue', 'lines' => [self::dr($ar, $total), self::cr($rev, $total)]]];
        if ($tax + $ship > 0) {
            $lines = [self::dr($rev, $tax + $ship)];
            if ($tax > 0) {
                $lines[] = self::cr(self::account($books, 'tax_payable'), $tax);
            }
            if ($ship > 0) {
                $lines[] = self::cr(self::account($books, 'shipping'), $ship);
            }
            $out[] = ['date' => $date, 'memo' => 'Tax and shipping moved out of revenue', 'lines' => $lines];
        }
        if ($cost > 0) {
            $out[] = ['date' => $date, 'memo' => 'Cost of goods sold', 'lines' => [self::dr(self::account($books, 'cogs'), $cost), self::cr(self::account($books, 'inventory'), $cost)]];
        }
        return $out;
    }

    /** @return list<array{date:string,memo:string,lines:list<array<string,string>>}> */
    public static function returnEntries(Ledger|CompanyBooks $books, array $return): array
    {
        [$date, $total, $tax, $ship] = self::read($return);
        $cost = self::cost($books, $return, 'received');
        if ($total === 0) {
            return [];
        }
        $ar = self::account($books, 'receivable');
        $ret = self::account($books, 'returns');
        $out = [['date' => $date, 'memo' => 'Sale return', 'lines' => [self::dr($ret, $total), self::cr($ar, $total)]]];
        if ($tax + $ship > 0) {
            $lines = [];
            if ($tax > 0) {
                $lines[] = self::dr(self::account($books, 'tax_payable'), $tax);
            }
            if ($ship > 0) {
                $lines[] = self::dr(self::account($books, 'shipping'), $ship);
            }
            $lines[] = self::cr($ret, $tax + $ship);
            $out[] = ['date' => $date, 'memo' => 'Tax and shipping taken back', 'lines' => $lines];
        }
        if ($cost > 0) {
            $out[] = ['date' => $date, 'memo' => 'Cost put back into inventory', 'lines' => [self::dr(self::account($books, 'inventory'), $cost), self::cr(self::account($books, 'cogs'), $cost)]];
        }
        return $out;
    }

    /** @return array{0:string,1:int,2:int,3:int} date, total, tax, shipping (millionths, split already capped) */
    private static function read(array $doc): array
    {
        $date = $doc['date'] ?? null;
        if (!is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new LedgerException('bad_date', 'a sale needs a date as YYYY-MM-DD');
        }
        $total = self::amount($doc, 'total', true);
        $tax = self::amount($doc, 'tax', false);
        foreach ($doc['lines'] ?? [] as $line) {
            $tax = Money::add($tax, self::amount(is_array($line) ? $line : [], 'tax', false));
        }
        $ship = self::amount($doc, 'shipping', false);
        $tax = min($tax, $total);
        $ship = min($ship, $total - $tax);
        return [$date, $total, $tax, $ship];
    }

    /**
     * Recalculate the cost of a posted sale or return: lines posted at zero take today's cost, every other line keeps
     * what it was posted at (see Costing\PostedCost), and the document is synced at its own date. The cost entry is
     * reversed and reposted by the document layer; a second call finds nothing at zero and changes nothing.
     * Pass the document as for entries() but without a cost; `kind` is "sale" or "sale_return".
     *
     * @param array<string,?string> $posted line id => posted cost
     * @param array<string,string>  $today  line id => cost today
     * @return array{result:array<string,int>,cost:array<string,mixed>}
     */
    public static function recalculate(Ledger|CompanyBooks $books, string $kind, string $id, int $revision, array $document, array $posted, array $today): array
    {
        $cost = \OpenAccountingBlock\Costing\PostedCost::recalculate($posted, $today);
        $document['cost'] = $cost['total'];
        $made = $kind === 'sale' ? self::entries($books, $document) : self::returnEntries($books, $document);
        $result = $books->documents()->sync($kind === 'sale' ? 'sales' : 'sale_returns', $id, $revision, $made);
        return ['result' => $result, 'cost' => $cost];
    }

    /**
     * Covers the oversold lines of a sale from the FIFO layers as they are now and syncs the document at its own date,
     * so the cost entry is reversed and reposted. Lines that were never short keep their cost. A second call changes
     * nothing. Works on one company's books.
     *
     * @param array<string,array{quantity:string,fallback:string}> $lines
     * @return array{result:array<string,int>,cover:array<string,mixed>}
     */
    public static function cover(Ledger|CompanyBooks $books, string $id, int $revision, array $document, \OpenAccountingBlock\Costing\Fifo $book, array $lines): array
    {
        $cover = \OpenAccountingBlock\Costing\Oversold::cover($book, 'sale:' . $id, $lines);
        $document['cost'] = $cover['total'];
        $result = $books->documents()->sync('sales', $id, $revision, self::entries($books, $document));
        return ['result' => $result, 'cover' => $cover];
    }

    /**
     * The cost trace of one posted sale: see Costing\Trace. Adds the entries the sale produced in these books, drafts
     * and reversals included, each with its lines.
     */
    public static function trace(Ledger|CompanyBooks $books, string $kind, string $id, \OpenAccountingBlock\Costing\Fifo $book, array $lines, array $expenses = []): array
    {
        $docKind = $kind === 'sale' ? 'sales' : 'sale_returns';
        $entries = [];
        foreach ($books->documentEntries($docKind, $id) as $e) {
            $j = $books->journal($e['id']);
            $rows = [];
            foreach ([$j, $books->journal($books->reversalOf($e['id']) ?? '')] as $k => $x) {
                if ($x === null) {
                    continue;
                }
                $entries[] = ['id' => $x['id'], 'date' => $x['date'], 'memo' => $x['memo'], 'status' => $x['status'], 'reversal' => $k === 1,
                    'lines' => array_map(fn ($l) => ['account' => $l['account'], 'code' => $books->accountInfo($l['account'])['code'] ?? '', 'debit' => Money::format($l['debit']), 'credit' => Money::format($l['credit'])], $x['lines'])];
            }
        }
        return \OpenAccountingBlock\Costing\Trace::sale($book, $kind . ':' . $id, $lines, $expenses, $entries);
    }

    /** The cost to move, in millionths: zero unless the status is the one that moves stock. */
    private static function cost(Ledger|CompanyBooks $books, array $doc, string $moving): int
    {
        $cost = self::amount($doc, 'cost', false);
        if ($books->costMethod() === 'off') {
            return 0;
        }
        return ($doc['status'] ?? null) === $moving ? $cost : 0;
    }

    private static function amount(array $doc, string $key, bool $required): int
    {
        if (!array_key_exists($key, $doc)) {
            if ($required) {
                throw new LedgerException('bad_amount', "a sale needs a $key");
            }
            return 0;
        }
        $v = Money::parse($doc[$key]);
        if ($v < 0) {
            throw new LedgerException('bad_amount', "$key cannot be negative");
        }
        return $v;
    }

    private static function account(Ledger|CompanyBooks $books, string $role): string
    {
        $a = $books->accountByRole($role);
        if ($a === null) {
            throw new LedgerException('role_missing', "no account has the role $role");
        }
        return $a['id'];
    }

    private static function dr(string $account, int $v): array
    {
        return ['account' => $account, 'debit' => Money::format($v), 'credit' => '0'];
    }

    private static function cr(string $account, int $v): array
    {
        return ['account' => $account, 'debit' => '0', 'credit' => Money::format($v)];
    }
}
