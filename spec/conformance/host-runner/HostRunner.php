<?php
declare(strict_types=1);

/**
 * Reference runner skeleton for the document-level conformance suite.
 *
 * It knows the case files and nothing about any ledger. A host application gives it one callable per
 * operation; the runner feeds each step to the callable, compares the answer with the case and
 * collects the differences. Copy this file, wire your own callables, run it.
 *
 * Callables receive the step (an array, exactly as in the case file) and return:
 *   start                    (array $accounts, array $case)  fresh empty books; no return value
 *   add_account, add_company (array $step)                   no return value
 *   check_sale_entries, check_purchase_entries               list of entries: [['lines' => [[role, debit, credit], ...]], ...]
 *   check_payment_entries, check_cash_entries                list of entries: [['lines' => [[account id, debit, credit], ...]], ...]
 *   sync_sale, sync_purchase, sync_payment, sync_cash,
 *   sync_document, delete_document                           counts: ['created' => n, 'unchanged' => n, 'replaced' => n, ...]
 *   count_entries            (array $step)                   int: entries in the books
 *   check_trial_balance      (array $step)                   ['balances' => [code => balance], 'balanced' => bool]
 *
 * A refusal is reported by throwing HostRefusal with the shared error code.
 * The runner compares only what the case states; it never decides a rule.
 */
final class HostRefusal extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
    }
}

final class HostRunner
{
    /** Operations of the document-level suite. A case is in the suite when every step uses only these. */
    public const OPS = [
        'add_account', 'add_company', 'count_entries', 'check_trial_balance',
        'check_sale_entries', 'sync_sale', 'check_purchase_entries', 'sync_purchase',
        'check_payment_entries', 'sync_payment', 'check_cash_entries', 'sync_cash',
        'sync_document', 'delete_document',
    ];

    private const COUNT_OPS = ['sync_sale', 'sync_purchase', 'sync_payment', 'sync_cash', 'sync_document', 'delete_document'];
    private const ENTRY_OPS = ['check_sale_entries', 'check_purchase_entries', 'check_payment_entries', 'check_cash_entries'];

    /** @param array<string, callable> $ops */
    public function __construct(private array $ops)
    {
        foreach (array_merge(['start'], self::OPS) as $name) {
            if (!isset($ops[$name]) || !is_callable($ops[$name])) {
                throw new InvalidArgumentException("missing callable for $name");
            }
        }
    }

    /** True when a case belongs to the document-level suite. */
    public static function inSuite(array $case): bool
    {
        foreach ($case['steps'] as $s) {
            if (!in_array($s['op'], self::OPS, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Run every suite case in a folder.
     * @return array{passed: string[], failed: array<string, string[]>, skipped: string[]}
     */
    public function runFolder(string $dir, string $only = ''): array
    {
        $files = glob(rtrim($dir, '/') . '/*.json') ?: [];
        sort($files);
        $report = ['passed' => [], 'failed' => [], 'skipped' => []];
        foreach ($files as $f) {
            $case = json_decode((string) file_get_contents($f), true, 512, JSON_THROW_ON_ERROR);
            if ($only !== '' && !str_contains($case['id'], $only)) {
                continue;
            }
            if (!self::inSuite($case)) {
                $report['skipped'][] = $case['id'];
                continue;
            }
            $diffs = $this->runCase($case);
            if ($diffs === []) {
                $report['passed'][] = $case['id'];
            } else {
                $report['failed'][$case['id']] = $diffs;
            }
        }
        return $report;
    }

    /** Run one case. Returns the differences, one sentence each; an empty list means it passed. */
    public function runCase(array $case): array
    {
        $diffs = [];
        try {
            ($this->ops['start'])($case['accounts'], $case);
        } catch (Throwable $e) {
            return ["start: {$e->getMessage()}"];
        }
        foreach ($case['steps'] as $i => $s) {
            $label = "step $i ({$s['op']})";
            $wantError = $s['error'] ?? null;
            try {
                $got = ($this->ops[$s['op']])($s);
            } catch (HostRefusal $e) {
                if ($wantError !== $e->errorCode) {
                    $diffs[] = "$label: " . ($wantError === null ? 'unexpected refusal ' : "expected refusal $wantError, got ") . $e->errorCode;
                }
                continue;
            } catch (Throwable $e) {
                $diffs[] = "$label: host failed with " . $e->getMessage();
                continue;
            }
            if ($wantError !== null) {
                $diffs[] = "$label: expected refusal $wantError, but it succeeded";
                continue;
            }
            foreach ($this->compare($s, $got) as $d) {
                $diffs[] = "$label: $d";
            }
        }
        if (isset($case['expect']['trial_balance'])) {
            try {
                $got = ($this->ops['check_trial_balance'])($case['expect']['trial_balance'] + ['op' => 'check_trial_balance']);
                foreach ($this->compare(['op' => 'check_trial_balance'] + $case['expect']['trial_balance'], $got) as $d) {
                    $diffs[] = "final trial balance: $d";
                }
            } catch (Throwable $e) {
                $diffs[] = 'final trial balance: ' . $e->getMessage();
            }
        }
        return $diffs;
    }

    private function compare(array $s, mixed $got): array
    {
        $op = $s['op'];
        if (in_array($op, self::ENTRY_OPS, true)) {
            return $got === $s['expect'] ? [] : ['entries ' . json_encode($got) . ' != ' . json_encode($s['expect'])];
        }
        if (in_array($op, self::COUNT_OPS, true)) {
            $out = [];
            // A short form: result is a string such as "created" for the document ops of older cases.
            $want = $s['result'] ?? [];
            foreach (is_array($want) ? $want : [$want => 1] as $k => $n) {
                if ((($got ?? [])[$k] ?? null) !== $n) {
                    $out[] = "count $k: expected " . json_encode($n) . ', got ' . json_encode($got);
                }
            }
            return $out;
        }
        if ($op === 'count_entries') {
            return $got === $s['count'] ? [] : ["expected {$s['count']} entries, found " . json_encode($got)];
        }
        if ($op === 'check_trial_balance') {
            $out = [];
            $have = $got['balances'] ?? [];
            $want = $s['balances'];
            ksort($have);
            ksort($want);
            if ($have !== $want) {
                $out[] = 'balances ' . json_encode($have) . ' != ' . json_encode($want);
            }
            if (($s['balanced'] ?? true) !== ($got['balanced'] ?? null)) {
                $out[] = 'balanced flag differs';
            }
            return $out;
        }
        return [];
    }
}
