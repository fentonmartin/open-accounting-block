<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * The purchase adapter: turns a purchase, or a purchase return, into the entries the document layer should hold.
 *
 * Example: a purchase of 1,110,000.00 (goods, tax and shipping together) that has been received debits inventory and
 * credits payable for 1,110,000.00. The same purchase still only ordered posts nothing, because an order is a promise,
 * not stock. Moving it from received back to ordered makes the document layer reverse the entry; receiving it again posts
 * it again.
 *
 * Policy decision: purchase tax is not split out. It stays in inventory, because the stock costs what was paid for it.
 * A purchase return, once completed, does the reverse: payable debited, inventory credited. A return that is not
 * completed posts nothing.
 *
 * Input is a plain array: date, total, and status ("received" for a purchase, "completed" for a return). Optional tax and
 * shipping are accepted and checked but do not change the entry, since the total already includes them. Accounts are found
 * by role in the given books. Pass the entries to Documents::sync() with the kinds "purchases" and "purchase_returns".
 */
final class Purchase
{
    /** @return list<array{date:string,memo:string,lines:list<array<string,string>>}> */
    public static function entries(Ledger|CompanyBooks $books, array $purchase): array
    {
        $total = self::read($purchase, 'received');
        if ($total === 0) {
            return [];
        }
        return [['date' => $purchase['date'], 'memo' => 'Purchase received', 'lines' => [
            self::line(self::account($books, 'inventory'), $total, true),
            self::line(self::account($books, 'payable'), $total, false),
        ]]];
    }

    /** @return list<array{date:string,memo:string,lines:list<array<string,string>>}> */
    public static function returnEntries(Ledger|CompanyBooks $books, array $return): array
    {
        $total = self::read($return, 'completed');
        if ($total === 0) {
            return [];
        }
        return [['date' => $return['date'], 'memo' => 'Purchase return', 'lines' => [
            self::line(self::account($books, 'payable'), $total, true),
            self::line(self::account($books, 'inventory'), $total, false),
        ]]];
    }

    /** The amount to post in millionths, zero when the status is not the one that moves stock. */
    private static function read(array $doc, string $moving): int
    {
        $date = $doc['date'] ?? null;
        if (!is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new LedgerException('bad_date', 'a purchase needs a date as YYYY-MM-DD');
        }
        $total = self::amount($doc, 'total', true);
        self::amount($doc, 'tax', false);
        self::amount($doc, 'shipping', false);
        return ($doc['status'] ?? null) === $moving ? $total : 0;
    }

    private static function amount(array $doc, string $key, bool $required): int
    {
        if (!array_key_exists($key, $doc)) {
            if ($required) {
                throw new LedgerException('bad_amount', "a purchase needs a $key");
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

    private static function line(string $account, int $v, bool $debit): array
    {
        return ['account' => $account, 'debit' => $debit ? Money::format($v) : '0', 'credit' => $debit ? '0' : Money::format($v)];
    }
}
