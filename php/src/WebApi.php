<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * A small read-only JSON API for a web page or a script.
 *
 * Example. `GET api.php?op=trial_balance&as_of=2026-03-31` with the header `Authorization: Bearer <token>` answers the
 * trial balance as JSON. Nothing here books, amends, reverses or deletes: the API has no write path at all.
 *
 * OFF by default: with no token configured every request is refused with 403 (`api_off`). The token is one shared
 * secret compared in constant time. Reads: accounts, entries (filters from, to, status, account, text; limit, offset), trial_balance, profit_loss, balance_sheet, health,
 * advice (health in plain words; lang en or id), export (format json, csv or text; currency), entry, companies. A `company` query value picks the books of one company (the default company when omitted).
 */
final class WebApi
{
    public const OPS = ['accounts', 'trial_balance', 'profit_loss', 'balance_sheet', 'health', 'advice', 'export', 'entry', 'entries', 'companies'];

    /**
     * @param array<string,string> $headers lower-case header names
     * @param array<string,string> $query
     * @return array{status:int,body:array}
     */
    public static function handle(Ledger $ledger, ?string $token, string $method, array $headers, array $query): array
    {
        if ($token === null || $token === '') {
            return ['status' => 403, 'body' => ['error' => 'api_off']];
        }
        $given = $headers['x-api-token'] ?? '';
        if (preg_match('/^Bearer\s+(.+)$/i', $headers['authorization'] ?? '', $m) === 1) {
            $given = trim($m[1]);
        }
        if (!hash_equals($token, $given)) {
            return ['status' => 401, 'body' => ['error' => 'bad_token']];
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            return ['status' => 405, 'body' => ['error' => 'read_only']];
        }
        $op = $query['op'] ?? '';
        if (!in_array($op, self::OPS, true)) {
            return ['status' => 404, 'body' => ['error' => 'unknown_op', 'ops' => self::OPS]];
        }
        try {
            $books = isset($query['company']) && $query['company'] !== '' ? $ledger->company($query['company']) : $ledger;
            switch ($op) {
                case 'companies':
                    return ['status' => 200, 'body' => ['companies' => $ledger->companies()]];
                case 'accounts':
                    return ['status' => 200, 'body' => ['accounts' => $books->accountsForSync()]];
                case 'trial_balance':
                    return ['status' => 200, 'body' => $books->trialBalance(self::date($query, 'as_of'))];
                case 'profit_loss':
                    $from = self::date($query, 'from') ?? gmdate('Y-01-01');
                    $to = self::date($query, 'to') ?? gmdate('Y-m-d');
                    return ['status' => 200, 'body' => Reports::profitAndLoss($books, $from, $to)];
                case 'balance_sheet':
                    return ['status' => 200, 'body' => Reports::balanceSheet($books, self::date($query, 'as_of') ?? gmdate('Y-m-d'))];
                case 'entries':
                    self::date($query, 'from');
                    self::date($query, 'to');
                    return ['status' => 200, 'body' => $books->entries(
                        array_intersect_key($query, array_flip(['from', 'to', 'status', 'account', 'text'])),
                        (int) ($query['limit'] ?? 50),
                        (int) ($query['offset'] ?? 0)
                    )];
                case 'health':
                    return ['status' => 200, 'body' => $books->health()];
                case 'advice':
                    return ['status' => 200, 'body' => $books->advice($query['lang'] ?? 'en')];
                case 'export':
                    $cur = $query['currency'] ?? 'XXX';
                    if (preg_match('/^[A-Z]{3}$/', $cur) !== 1) {
                        throw new LedgerException('bad_option', 'currency must be three capital letters');
                    }
                    return ['status' => 200, 'body' => match ($query['format'] ?? 'json') {
                        'json' => ['format' => 'json', 'document' => $books->export($cur)],
                        'csv' => ['format' => 'csv', 'files' => $books->exportCsv()],
                        'text' => ['format' => 'text', 'text' => $books->exportText($cur)],
                        default => throw new LedgerException('bad_option', 'format must be json, csv or text'),
                    }];
                default: // entry
                    $e = isset($query['id']) ? $books->journal($query['id']) : (isset($query['key']) ? $books->journalByKey($query['key']) : null);
                    if ($e === null) {
                        return ['status' => 404, 'body' => ['error' => 'unknown_entry']];
                    }
                    $e['lines'] = array_map(fn ($l) => ['account' => $l['account'], 'debit' => Money::format($l['debit']), 'credit' => Money::format($l['credit']), 'memo' => $l['memo']], $e['lines']);
                    return ['status' => 200, 'body' => $e];
            }
        } catch (LedgerException $e) {
            return ['status' => 400, 'body' => ['error' => $e->errorCode, 'message' => $e->getMessage()]];
        }
    }

    /** @param array<string,string> $q */
    private static function date(array $q, string $name): ?string
    {
        if (!isset($q[$name]) || $q[$name] === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $q[$name]) !== 1) {
            throw new LedgerException('bad_date', "$name must be YYYY-MM-DD");
        }
        return $q[$name];
    }
}
