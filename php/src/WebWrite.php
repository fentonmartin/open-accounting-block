<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * The write side of the web app, for a signed-in person only.
 *
 * Example. `POST write.php` with `{"op":"post_draft","id":"..."}` and the header `Authorization: Bearer <write token>`
 * posts a draft. The write token is NOT the read token and is never given to an assistant: AI output stays a draft
 * and an assistant has no path here. OFF by default (403 `write_off`) until OAB_API_WRITE_TOKEN is set.
 *
 * Ops: save_draft (an entry, always stored as a draft), post_draft, discard_draft, reverse (reason required),
 * amend (replacement entry and reason required), import (`document` = an exchange document, or `files` = the three CSV texts;
 * `dry_run` is true unless the body says false, so the default is a report that writes nothing). Only POST with a JSON body. A `company` value picks the books.
 */
final class WebWrite
{
    public const OPS = ['save_draft', 'post_draft', 'discard_draft', 'reverse', 'amend', 'import'];

    /**
     * @param array<string,string> $headers lower-case header names
     * @param array<string,mixed> $body decoded JSON body
     * @return array{status:int,body:array}
     */
    public static function handle(Ledger $ledger, ?string $token, string $method, array $headers, array $body): array
    {
        if ($token === null || $token === '') {
            return ['status' => 403, 'body' => ['error' => 'write_off']];
        }
        $given = $headers['x-api-token'] ?? '';
        if (preg_match('/^Bearer\s+(.+)$/i', $headers['authorization'] ?? '', $m) === 1) {
            $given = trim($m[1]);
        }
        if (!hash_equals($token, $given)) {
            return ['status' => 401, 'body' => ['error' => 'bad_token']];
        }
        if ($method !== 'POST') {
            return ['status' => 405, 'body' => ['error' => 'post_only']];
        }
        $op = (string) ($body['op'] ?? '');
        if (!in_array($op, self::OPS, true)) {
            return ['status' => 404, 'body' => ['error' => 'unknown_op', 'ops' => self::OPS]];
        }
        try {
            $company = (string) ($body['company'] ?? '');
            $books = $company !== '' ? $ledger->company($company) : $ledger;
            $id = (string) ($body['id'] ?? '');
            $reason = trim((string) ($body['reason'] ?? ''));
            switch ($op) {
                case 'save_draft':
                    $e = is_array($body['entry'] ?? null) ? $body['entry'] : throw new LedgerException('bad_option', 'entry is required');
                    $e['status'] = 'draft';
                    $e['key'] = $e['key'] ?? ('manual:' . bin2hex(random_bytes(6)) . ':1');
                    $e['source'] = ['kind' => 'manual', 'id' => $e['key'], 'revision' => 1];
                    return ['status' => 200, 'body' => $books->record($e)];
                case 'post_draft':
                    $books->postDraft($id);
                    return ['status' => 200, 'body' => ['id' => $id, 'status' => 'posted']];
                case 'discard_draft':
                    $books->discardDraft($id);
                    return ['status' => 200, 'body' => ['id' => $id, 'discarded' => true]];
                case 'reverse':
                    if ($reason === '') {
                        throw new LedgerException('reason_required', 'a reversal needs a reason');
                    }
                    return ['status' => 200, 'body' => ['id' => $books->reverse($id)]];
                case 'import':
                    $dry = ($body['dry_run'] ?? true) !== false;
                    if (is_array($body['files'] ?? null)) {
                        return ['status' => 200, 'body' => ['dry_run' => $dry, 'report' => $books->importCsv($body['files'], $dry)]];
                    }
                    $doc = is_array($body['document'] ?? null) ? $body['document'] : throw new LedgerException('bad_document', 'document or files is required');
                    return ['status' => 200, 'body' => ['dry_run' => $dry, 'report' => $books->import($doc, $dry)]];
                default: // amend
                    $r = is_array($body['entry'] ?? null) ? $body['entry'] : throw new LedgerException('bad_option', 'entry is required');
                    return ['status' => 200, 'body' => ['id' => $books->amend($id, $r, $reason)]];
            }
        } catch (LedgerException $e) {
            return ['status' => 400, 'body' => ['error' => $e->errorCode, 'message' => $e->getMessage()]];
        }
    }
}
