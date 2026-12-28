<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * The cash adapter: expenses, deposits, opening balances, till float and transfers, as entries for the document layer.
 *
 * Example: 40.00 spent on rent, paid from the bank. The expense names the rent account as its category, so the entry
 * debits rent and credits the bank. With no category (or a category account that is switched off) the entry debits
 * the account with the role "expense" instead. A deposit is the mirror: money goes into the paying account and the
 * category account is credited, else the account with the role "equity".
 *
 * Kinds:
 *  - expense: {date, amount, account (paying), category?}
 *  - deposit: {date, amount, account (receiving), category?}
 *  - opening: {date, amount, account}: a new cash, bank or drawer account starts with this balance, against the
 *    "equity" role. It is one document per account (see documentId), so it posts once; a later revision is a correction.
 *  - float: {date, amount, from, to}: cash handed to a till, a plain move between two accounts.
 *  - transfer: {date, amount, from, to, difference?}: `amount` leaves "from"; "to" receives amount plus the signed
 *    difference. A gain (difference above zero) is credited to the role "transfer_gain" (else "revenue"); a loss is
 *    debited to the role "transfer_loss" (else "expense"). No difference: exactly a move.
 * A total of zero makes no entry; a negative amount is refused (bad_amount).
 */
final class Cash
{
    private const KINDS = ['expense' => 'expenses', 'deposit' => 'deposits', 'opening' => 'openings', 'float' => 'transfers', 'transfer' => 'transfers'];

    /** The document kind to give to Documents::sync(). */
    public static function documentKind(string $kind): string
    {
        return self::KINDS[$kind] ?? throw new LedgerException('bad_document', "unknown cash kind $kind");
    }

    /** The document id: an opening balance always uses its account, so it cannot post twice. */
    public static function documentId(string $kind, array $doc, string $id): string
    {
        self::documentKind($kind);
        return $kind === 'opening' ? (string) ($doc['account'] ?? $id) : $id;
    }

    /** @return list<array{date:string,memo:string,lines:list<array<string,string>>}> */
    public static function entries(Ledger|CompanyBooks $books, string $kind, array $d): array
    {
        self::documentKind($kind);
        $date = $d['date'] ?? null;
        if (!is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new LedgerException('bad_date', 'a cash document needs a date as YYYY-MM-DD');
        }
        $v = self::amount($d['amount'] ?? null);
        $memo = ucfirst($kind);
        $lines = [];
        switch ($kind) {
            case 'expense':
                $lines = [self::line(self::target($books, $d, 'expense'), $v, true), self::line(self::need($d, 'account'), $v, false)];
                break;
            case 'deposit':
                $lines = [self::line(self::need($d, 'account'), $v, true), self::line(self::target($books, $d, 'equity'), $v, false)];
                break;
            case 'opening':
                $lines = [self::line(self::need($d, 'account'), $v, true), self::line(self::role($books, 'equity'), $v, false)];
                break;
            case 'float':
                $lines = [self::line(self::need($d, 'to'), $v, true), self::line(self::need($d, 'from'), $v, false)];
                break;
            default:
                $diff = array_key_exists('difference', $d) ? Money::parse($d['difference']) : 0;
                $lines = [self::line(self::need($d, 'to'), $v + $diff, true), self::line(self::need($d, 'from'), $v, false)];
                if ($diff > 0) {
                    $lines[] = self::line(self::role($books, 'transfer_gain', 'revenue'), $diff, false);
                } elseif ($diff < 0) {
                    $lines[] = self::line(self::role($books, 'transfer_loss', 'expense'), -$diff, true);
                }
        }
        if ($v === 0) {
            return [];
        }
        return [['date' => $date, 'memo' => $memo, 'lines' => array_values(array_filter($lines, fn ($l) => $l['debit'] !== '0' || $l['credit'] !== '0'))]];
    }

    /** The category account when it exists and is active, else the account with the fallback role. */
    private static function target(Ledger|CompanyBooks $books, array $d, string $fallbackRole): string
    {
        $cat = $d['category'] ?? null;
        if (is_string($cat) && $cat !== '') {
            $a = $books->accountInfo($cat);
            if ($a === null || (int) $a['active'] === 1) {
                return $cat; // an unknown account is refused when the entry posts
            }
        }
        return self::role($books, $fallbackRole);
    }

    private static function role(Ledger|CompanyBooks $books, string ...$roles): string
    {
        foreach ($roles as $r) {
            $a = $books->accountByRole($r);
            if ($a !== null) {
                return $a['id'];
            }
        }
        throw new LedgerException('role_missing', 'no account has the role ' . $roles[0]);
    }

    private static function need(array $d, string $key): string
    {
        $a = $d[$key] ?? null;
        if (!is_string($a) || $a === '') {
            throw new LedgerException('bad_document', "a cash document needs $key");
        }
        return $a;
    }

    private static function amount(mixed $amount): int
    {
        if ($amount === null) {
            throw new LedgerException('bad_amount', 'a cash document needs an amount');
        }
        $v = Money::parse($amount);
        if ($v < 0) {
            throw new LedgerException('bad_amount', 'an amount cannot be negative');
        }
        return $v;
    }

    private static function line(string $account, int $v, bool $debit): array
    {
        return ['account' => $account, 'debit' => $debit ? Money::format($v) : '0', 'credit' => $debit ? '0' : Money::format($v)];
    }
}
