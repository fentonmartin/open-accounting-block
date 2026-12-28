<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * The payment adapter: turns a payment into the entry the document layer should hold.
 *
 * Example: a customer pays 500,000.00 into the bank. The entry debits the bank and credits receivable, so what the
 * customer owes goes down. A supplier payment is the other way round: payable is debited, the paying account credited.
 * A payment that gives money back (a refund of a sale, or a supplier refunding a purchase return) runs in the opposite
 * direction of its kind.
 *
 * Four kinds: "sale" (customer pays us), "purchase" (we pay a supplier), "sale_return" (we refund a customer) and
 * "purchase_return" (a supplier refunds us). Each has its own document kind, so payment 1 of a sale and payment 1 of a
 * purchase are two documents. See documentKind().
 *
 * The paying account is an input: an account id, not a role lookup. A payment is either one amount and one account, or
 * "parts", a list of account and amount (cash and card together, say). Parts make one entry with one line per paying
 * account, and the receivable or payable line carries the total. Only receivable and payable are found by role.
 * A total of zero makes no entry. Editing and deleting go through Documents::sync() and Documents::delete().
 */
final class Payment
{
    private const KINDS = [
        'sale' => ['payments', 'receivable', true],
        'purchase' => ['purchase_payments', 'payable', false],
        'sale_return' => ['sale_return_payments', 'receivable', false],
        'purchase_return' => ['purchase_return_payments', 'payable', true],
    ];

    /** The document kind to give to Documents::sync() for a payment kind. */
    public static function documentKind(string $kind): string
    {
        return self::spec($kind)[0];
    }

    /** @return list<array{date:string,memo:string,lines:list<array<string,string>>}> */
    public static function entries(Ledger|CompanyBooks $books, string $kind, array $payment): array
    {
        [, $role, $paidIn] = self::spec($kind);
        $date = $payment['date'] ?? null;
        if (!is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new LedgerException('bad_date', 'a payment needs a date as YYYY-MM-DD');
        }
        $parts = self::parts($payment);
        $total = array_sum(array_column($parts, 1));
        if ($total === 0) {
            return [];
        }
        $other = $books->accountByRole($role);
        if ($other === null) {
            throw new LedgerException('role_missing', "no account has the role $role");
        }
        // The paying side is debited when money comes in, credited when it goes out.
        $lines = [];
        if ($paidIn) {
            foreach ($parts as [$account, $v]) {
                $lines[] = self::line($account, $v, true);
            }
            $lines[] = self::line($other['id'], $total, false);
        } else {
            $lines[] = self::line($other['id'], $total, true);
            foreach ($parts as [$account, $v]) {
                $lines[] = self::line($account, $v, false);
            }
        }
        return [['date' => $date, 'memo' => 'Payment ' . str_replace('_', ' ', $kind), 'lines' => $lines]];
    }

    private static function spec(string $kind): array
    {
        return self::KINDS[$kind] ?? throw new LedgerException('bad_document', "unknown payment kind $kind");
    }

    /** @return list<array{string,int}> */
    private static function parts(array $payment): array
    {
        if (array_key_exists('parts', $payment)) {
            if (array_key_exists('amount', $payment) || array_key_exists('account', $payment)) {
                throw new LedgerException('bad_document', 'give either amount and account, or parts');
            }
            if (!is_array($payment['parts']) || $payment['parts'] === []) {
                throw new LedgerException('bad_document', 'parts must be a non-empty list');
            }
            $parts = [];
            foreach ($payment['parts'] as $p) {
                $parts[] = self::part($p['account'] ?? null, $p['amount'] ?? null);
            }
            return $parts;
        }
        return [self::part($payment['account'] ?? null, $payment['amount'] ?? null, true)];
    }

    /** @return array{string,int} */
    private static function part(mixed $account, mixed $amount, bool $amountFirst = false): array
    {
        if ($amount === null) {
            throw new LedgerException('bad_amount', 'a payment needs an amount');
        }
        $v = Money::parse($amount);
        if ($v < 0) {
            throw new LedgerException('bad_amount', 'a payment cannot be negative');
        }
        if (!is_string($account) || $account === '') {
            throw new LedgerException('bad_document', 'a payment needs the paying account');
        }
        return [$account, $v];
    }

    private static function line(string $account, int $v, bool $debit): array
    {
        return ['account' => $account, 'debit' => $debit ? Money::format($v) : '0', 'credit' => $debit ? '0' : Money::format($v)];
    }
}
