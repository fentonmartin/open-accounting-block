<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * Tools for an AI assistant, spoken over stdio in the Model Context Protocol shape (one JSON-RPC message per line).
 *
 * Example. An assistant asks `tools/list`, then calls `trial_balance` with {"as_of":"2026-03-31"} and reads the
 * answer. To suggest a booking it calls `propose_entry`; the entry waits in the approval queue for a person.
 *
 * Five tools, and that is the whole list: list_accounts, trial_balance, health, get_entry (reads) and propose_entry
 * (goes to the approval queue). There is NO tool that posts, approves, reverses, amends or deletes. A name that is
 * not in the list is refused, so the surface cannot grow by accident: the list is a constant, and a test checks it.
 */
final class AgentTools
{
    public const PROTOCOL = '2024-11-05';
    public const NAMES = ['list_accounts', 'trial_balance', 'health', 'get_entry', 'propose_entry'];

    public function __construct(private Ledger|CompanyBooks $ledger, private string $version = '0')
    {
    }

    /** @return list<array<string,mixed>> */
    public static function definitions(): array
    {
        $none = ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
        $line = ['type' => 'object', 'required' => ['account'], 'additionalProperties' => false, 'properties' => [
            'account' => ['type' => 'string', 'description' => 'Account id from list_accounts (a posting, active account).'],
            'debit' => ['type' => 'string', 'description' => 'Decimal string such as "12.50". Omit or "0" when the line is a credit.'],
            'credit' => ['type' => 'string', 'description' => 'Decimal string. Omit or "0" when the line is a debit.'],
            'memo' => ['type' => 'string'],
        ]];
        return [
            ['name' => 'list_accounts', 'description' => 'List the chart of accounts: id, code, name, type, role, posting, active. Read only.', 'inputSchema' => $none],
            ['name' => 'trial_balance', 'description' => 'Trial balance of posted entries (drafts never count), optionally up to a date. Amounts are decimal strings. Read only.', 'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'as_of' => ['type' => 'string', 'description' => 'YYYY-MM-DD. Omit for today and all earlier entries.'],
            ]]],
            ['name' => 'health', 'description' => 'Structural health check: a list of findings with severity and a suggested fix kind. Read only.', 'inputSchema' => $none],
            ['name' => 'get_entry', 'description' => 'Read one journal entry by id or by key, with its lines. Read only.', 'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'id' => ['type' => 'string'], 'key' => ['type' => 'string'],
            ]]],
            ['name' => 'propose_entry', 'description' => 'Propose a journal entry. It goes to the approval queue as pending and is NOT booked. A person approves or rejects it. The same key with the same content returns the same proposal.', 'inputSchema' => ['type' => 'object', 'required' => ['key', 'date', 'lines'], 'additionalProperties' => false, 'properties' => [
                'key' => ['type' => 'string', 'description' => 'Idempotency key, for example "bank:2026-03:row-17".'],
                'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'memo' => ['type' => 'string', 'description' => 'Cite the source (statement line, document number). Start with "CHECK:" when you are guessing.'],
                'reference' => ['type' => 'string'],
                'lines' => ['type' => 'array', 'minItems' => 2, 'items' => $line],
            ]]],
        ];
    }

    /**
     * Handle one decoded JSON-RPC message. Returns the response array, or null for a notification (no answer).
     *
     * @return array<string,mixed>|null
     */
    public function handle(array $msg): ?array
    {
        $id = $msg['id'] ?? null;
        $method = $msg['method'] ?? null;
        $isNote = !array_key_exists('id', $msg);
        if (!is_string($method)) {
            return $isNote ? null : self::error($id, -32600, 'invalid request');
        }
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
        switch ($method) {
            case 'initialize':
                return self::ok($id, [
                    'protocolVersion' => self::PROTOCOL,
                    'capabilities' => ['tools' => new \stdClass()],
                    'serverInfo' => ['name' => 'oab-tools', 'version' => $this->version],
                ]);
            case 'ping':
                return $isNote ? null : self::ok($id, new \stdClass());
            case 'tools/list':
                return self::ok($id, ['tools' => self::definitions()]);
            case 'tools/call':
                $name = $params['name'] ?? null;
                if (!is_string($name) || !in_array($name, self::NAMES, true)) {
                    return self::error($id, -32602, 'unknown tool: ' . (is_string($name) ? $name : ''));
                }
                $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
                try {
                    $out = $this->call($name, $args);
                    return self::ok($id, ['content' => [['type' => 'text', 'text' => self::json($out)]], 'isError' => false]);
                } catch (LedgerException $e) {
                    return self::ok($id, ['content' => [['type' => 'text', 'text' => self::json(['code' => $e->errorCode, 'message' => $e->getMessage()])]], 'isError' => true]);
                }
        }
        return $isNote ? null : self::error($id, -32601, "method not found: $method");
    }

    /** @return array<string,mixed> */
    private function call(string $name, array $a): array
    {
        switch ($name) {
            case 'list_accounts':
                return ['accounts' => array_map(fn ($x) => array_intersect_key($x, array_flip(['id', 'code', 'name', 'type', 'role', 'posting', 'active', 'parent', 'tax_code'])), $this->ledger->accountsForSync())];
            case 'trial_balance':
                $asOf = isset($a['as_of']) ? (string) $a['as_of'] : null;
                if ($asOf !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf) !== 1) {
                    throw new LedgerException('bad_date', 'as_of must be YYYY-MM-DD');
                }
                return $this->ledger->trialBalance($asOf);
            case 'health':
                return $this->ledger->health();
            case 'get_entry':
                $e = isset($a['id']) ? $this->ledger->journal((string) $a['id']) : (isset($a['key']) ? $this->ledger->journalByKey((string) $a['key']) : null);
                if ($e === null) {
                    throw new LedgerException('unknown_entry', 'no such entry');
                }
                $e['lines'] = array_map(fn ($l) => ['account' => $l['account'], 'debit' => Money::format($l['debit']), 'credit' => Money::format($l['credit']), 'memo' => $l['memo']], $e['lines']);
                return $e;
            default: // propose_entry
                $key = (string) ($a['key'] ?? '');
                $entry = array_intersect_key($a, array_flip(['date', 'memo', 'reference', 'lines']));
                foreach ($entry['lines'] ?? [] as $i => $l) {
                    if (is_array($l)) {
                        // The side not given is zero, so an assistant may send just one amount per line.
                        $entry['lines'][$i] = array_intersect_key($l, array_flip(['account', 'debit', 'credit', 'memo'])) + ['debit' => '0', 'credit' => '0'];
                    }
                }
                return $this->ledger->approvals()->propose($key, $entry);
        }
    }

    /** Read lines from $in until it ends, write one answer line per request to $out. */
    public function serve($in, $out): void
    {
        while (($line = fgets($in)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $msg = json_decode($line, true);
            $res = is_array($msg) ? $this->handle($msg) : self::error(null, -32700, 'parse error');
            if ($res !== null) {
                fwrite($out, self::json($res) . "\n");
                fflush($out);
            }
        }
    }

    private static function ok(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    private static function json(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) ?: '{}';
    }
}
