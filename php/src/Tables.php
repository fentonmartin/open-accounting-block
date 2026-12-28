<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

/**
 * Flat exports of one company's books: three CSV files and a plain-text ledger.
 *
 * Example: the CSV set has accounts.csv (one row per account), entries.csv (one row per entry) and lines.csv (one row per
 * line, pointing at its entry by id and its place by position). A spreadsheet opens them; importCsv() reads them back.
 *
 * Rules:
 *  - CSV follows RFC 4180: comma separated, CRLF after every row, a field with a comma, quote or line break is wrapped
 *    in double quotes and a quote inside is doubled. The first row is the header. Amounts are decimal strings;
 *  - an empty cell means "not set" (so an empty memo and no memo are the same thing); booleans are true or false;
 *  - columns are fixed (see ACCOUNTS, ENTRIES, LINES). On import only the required ones must be there, extra columns
 *    are ignored, and lines are ordered by position (file order when there is no position column);
 *  - a line whose entry is not in the entries file, a missing required column or a quote left open refuse the whole set
 *    (bad_document) before anything is written. The rows then go through Ledger::import, so keys, conflicts and the
 *    dry run behave exactly as for a JSON file;
 *  - the plain-text format is export only (see text()).
 */
final class Tables
{
    public const ACCOUNTS = ['id', 'code', 'name', 'type', 'posting', 'parent', 'role', 'active', 'tax_code'];
    public const ENTRIES = ['id', 'key', 'date', 'status', 'memo', 'reference', 'source_kind', 'source_id', 'source_revision', 'reverses', 'amends', 'amend_reason', 'origin', 'link'];
    public const LINES = ['entry', 'position', 'account', 'debit', 'credit', 'memo'];

    private const SIGNS = ['asset' => 'Assets', 'liability' => 'Liabilities', 'equity' => 'Equity', 'income' => 'Income', 'expense' => 'Expenses'];

    /** @return array{accounts:string,entries:string,lines:string} */
    public static function csv(array $doc): array
    {
        $accounts = [self::ACCOUNTS];
        foreach ($doc['accounts'] as $a) {
            $accounts[] = [$a['id'], $a['code'], $a['name'], $a['type'], ($a['posting'] ?? true) ? 'true' : 'false', $a['parent'] ?? '', $a['role'] ?? '',
                ($a['active'] ?? true) ? 'true' : 'false', $a['tax_code'] ?? ''];
        }
        $entries = [self::ENTRIES];
        $lines = [self::LINES];
        foreach ($doc['journals'] as $j) {
            $s = $j['source'] ?? null;
            $entries[] = [$j['id'], $j['key'], $j['date'], $j['status'], $j['memo'] ?? '', $j['reference'] ?? '', $s['kind'] ?? '', isset($s['id']) ? (string) $s['id'] : '',
                isset($s['revision']) ? (string) $s['revision'] : '', $j['reverses'] ?? '', $j['amends'] ?? '', $j['amend_reason'] ?? '', $j['origin'] ?? '', $j['link'] ?? ''];
            foreach ($j['lines'] as $i => $l) {
                $lines[] = [$j['id'], (string) ($i + 1), $l['account'], $l['debit'], $l['credit'], $l['memo'] ?? ''];
            }
        }
        return ['accounts' => self::write($accounts), 'entries' => self::write($entries), 'lines' => self::write($lines)];
    }

    /** Build an exchange document (version 1, no currency known) from the three CSV texts. */
    public static function document(array $files): array
    {
        $accounts = self::table($files, 'accounts', ['id', 'code', 'name', 'type']);
        $entries = self::table($files, 'entries', ['id', 'key', 'date']);
        $lines = self::table($files, 'lines', ['entry', 'account', 'debit', 'credit']);
        $doc = ['format' => 'open-accounting-block', 'version' => 1, 'currency' => 'XXX', 'accounts' => [], 'journals' => []];
        foreach ($accounts as $r) {
            $a = ['id' => $r['id'], 'code' => $r['code'], 'name' => $r['name'], 'type' => $r['type'],
                'posting' => self::flag($r['posting'] ?? '', true), 'active' => self::flag($r['active'] ?? '', true)];
            foreach (['parent', 'role', 'tax_code'] as $k) {
                if (($r[$k] ?? '') !== '') {
                    $a[$k] = $r[$k];
                }
            }
            $doc['accounts'][] = $a;
        }
        $byEntry = [];
        foreach ($lines as $n => $r) {
            $pos = ($r['position'] ?? '') === '' ? null : $r['position'];
            if ($pos !== null && preg_match('/^[1-9][0-9]*$/', $pos) !== 1) {
                throw new LedgerException('bad_document', 'a line position is a whole number from 1');
            }
            $l = ['account' => $r['account'], 'debit' => $r['debit'] === '' ? '0' : $r['debit'], 'credit' => $r['credit'] === '' ? '0' : $r['credit']];
            if (($r['memo'] ?? '') !== '') {
                $l['memo'] = $r['memo'];
            }
            $byEntry[$r['entry']][] = [$pos === null ? $n + 1 : (int) $pos, $n, $l];
        }
        $known = [];
        foreach ($entries as $r) {
            $known[$r['id']] = true;
            $j = ['id' => $r['id'], 'key' => $r['key'], 'date' => $r['date'], 'status' => ($r['status'] ?? '') === '' ? 'posted' : $r['status']];
            foreach (['memo', 'reference', 'reverses', 'amends', 'amend_reason', 'origin', 'link'] as $k) {
                if (($r[$k] ?? '') !== '') {
                    $j[$k] = $r[$k];
                }
            }
            if (($r['source_kind'] ?? '') !== '') {
                $src = ['kind' => $r['source_kind'], 'id' => $r['source_id'] ?? ''];
                if (($r['source_revision'] ?? '') !== '') {
                    $src['revision'] = (int) $r['source_revision'];
                }
                $j['source'] = $src;
            }
            $rows = $byEntry[$r['id']] ?? [];
            usort($rows, fn ($x, $y) => [$x[0], $x[1]] <=> [$y[0], $y[1]]);
            $j['lines'] = array_map(fn ($x) => $x[2], $rows);
            $doc['journals'][] = $j;
        }
        foreach (array_keys($byEntry) as $id) {
            if (!isset($known[$id])) {
                throw new LedgerException('bad_document', "lines.csv has a line for entry $id, which entries.csv does not list");
            }
        }
        return $doc;
    }

    /**
     * Plain-text ledger, dialect 1 (readable by ledger-cli style tools):
     *  - a comment line, then one `account` directive per account: `account Assets:Cash`. The name is the account type
     *    (Assets, Liabilities, Equity, Income, Expenses), the names of its parents, then its own name, joined by colons.
     *    A colon in a name becomes a hyphen and runs of spaces become one. Two accounts that would get the same name
     *    get their code in brackets. The tags `; id:`, `; code:`, `; role:` and `; tax_code:` follow on indented lines;
     *  - one block per entry, oldest first (date, then file order): `DATE STATUS (KEY) MEMO` where STATUS is `*` for a
     *    posted entry and `!` for a draft, KEY is the entry key (a closing parenthesis in it becomes a bracket) and MEMO
     *    the memo with line breaks as spaces. Then the tags `; id:`, `; reference:`, `; reverses:`, `; link:`, and one
     *    line per entry line: the account name, two spaces, the signed amount and the currency. A debit is positive, a
     *    credit negative. A line memo is a `; ` comment on the line after it;
     *  - the amounts are the decimal strings of the ledger, never rounded. Nothing here is read back by this engine.
     */
    public static function text(array $doc, string $currency): string
    {
        $byId = [];
        foreach ($doc['accounts'] as $a) {
            $byId[$a['id']] = $a;
        }
        $names = [];
        $used = [];
        foreach ($doc['accounts'] as $a) {
            $parts = [];
            $cur = $a;
            for ($guard = 0; $cur !== null && $guard < 50; $guard++) {
                array_unshift($parts, self::clean($cur['name']));
                $cur = isset($cur['parent']) ? ($byId[$cur['parent']] ?? null) : null;
            }
            $name = (self::SIGNS[$a['type']] ?? 'Unknown') . ':' . implode(':', $parts);
            if (isset($used[$name])) {
                $name .= ' [' . self::clean($a['code']) . ']';
            }
            $used[$name] = true;
            $names[$a['id']] = $name;
        }
        $out = ['; open-accounting-block plain text, dialect 1', ''];
        foreach ($doc['accounts'] as $a) {
            $out[] = 'account ' . $names[$a['id']];
            $out[] = '    ; id: ' . $a['id'];
            $out[] = '    ; code: ' . $a['code'];
            foreach (['role', 'tax_code'] as $k) {
                if (isset($a[$k])) {
                    $out[] = "    ; $k: " . $a[$k];
                }
            }
        }
        $journals = $doc['journals'];
        $order = array_keys($journals);
        usort($order, fn ($x, $y) => [$journals[$x]['date'], $x] <=> [$journals[$y]['date'], $y]);
        foreach ($order as $i) {
            $j = $journals[$i];
            $head = $j['date'] . ' ' . ($j['status'] === 'posted' ? '*' : '!') . ' (' . str_replace(')', ']', self::oneLine($j['key'])) . ')';
            if (($j['memo'] ?? '') !== '') {
                $head .= ' ' . self::oneLine($j['memo']);
            }
            $out[] = '';
            $out[] = $head;
            $out[] = '    ; id: ' . $j['id'];
            foreach (['reference', 'reverses', 'link'] as $k) {
                if (($j[$k] ?? '') !== '') {
                    $out[] = "    ; $k: " . self::oneLine((string) $j[$k]);
                }
            }
            foreach ($j['lines'] as $l) {
                $amount = Money::parse($l['debit']) - Money::parse($l['credit']);
                $text = $amount < 0 ? '-' . $l['credit'] : $l['debit'];
                $out[] = '    ' . ($names[$l['account']] ?? $l['account']) . '  ' . $text . ' ' . $currency;
                if (($l['memo'] ?? '') !== '') {
                    $out[] = '    ; ' . self::oneLine($l['memo']);
                }
            }
        }
        return implode("\n", $out) . "\n";
    }

    /** @param list<list<string>> $rows */
    private static function write(array $rows): string
    {
        $out = '';
        foreach ($rows as $row) {
            $out .= implode(',', array_map(function ($c) {
                $c = (string) $c;
                return preg_match('/[",\r\n]/', $c) === 1 ? '"' . str_replace('"', '""', $c) . '"' : $c;
            }, $row)) . "\r\n";
        }
        return $out;
    }

    /** @return list<array<string,string>> rows keyed by header name */
    private static function table(array $files, string $name, array $required): array
    {
        if (!isset($files[$name]) || !is_string($files[$name])) {
            throw new LedgerException('bad_document', "the CSV set needs $name");
        }
        $rows = Reconciliation::parseCsv(preg_replace('/^\xEF\xBB\xBF/', '', $files[$name]));
        if ($rows === []) {
            throw new LedgerException('bad_document', "$name has no header row");
        }
        $head = array_map('trim', array_shift($rows));
        foreach ($required as $col) {
            if (!in_array($col, $head, true)) {
                throw new LedgerException('bad_document', "$name lacks the column $col");
            }
        }
        $out = [];
        foreach ($rows as $n => $r) {
            if (count($r) > count($head) || count($r) < count($head) && trim(implode('', $r)) !== '') {
                throw new LedgerException('bad_document', "$name row " . ($n + 2) . ' has ' . count($r) . ' cells, the header has ' . count($head));
            }
            $r = array_pad($r, count($head), '');
            $out[] = array_combine($head, $r);
        }
        return $out;
    }

    private static function flag(string $v, bool $default): bool
    {
        $v = strtolower(trim($v));
        if ($v === '') {
            return $default;
        }
        if ($v !== 'true' && $v !== 'false') {
            throw new LedgerException('bad_document', 'a flag is true or false, not ' . $v);
        }
        return $v === 'true';
    }

    private static function oneLine(string $s): string
    {
        return trim(preg_replace('/\s*[\r\n]+\s*/', ' ', $s));
    }

    private static function clean(string $name): string
    {
        return trim(preg_replace('/ {2,}/', ' ', str_replace(':', '-', self::oneLine($name))));
    }
}
