<?php
declare(strict_types=1);

// Runs the document-level conformance suite through the reference runner skeleton, wired to this repository's engine.
// It is also the worked example of the guide: every callable below is what a host application writes against its own ledger.
//   php php/tests/host-runner.php           the suite
//   php php/tests/host-runner.php payment   only cases whose id contains the word

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/../../spec/conformance/host-runner/HostRunner.php';

use OpenAccountingBlock\Cash;
use OpenAccountingBlock\Ledger;
use OpenAccountingBlock\LedgerException;
use OpenAccountingBlock\Payment;
use OpenAccountingBlock\Purchase;
use OpenAccountingBlock\Sale;

$books = null;
$view = function (array $step) use (&$books) {
    return isset($step['company']) ? $books->company($step['company']) : $books;
};
// Turn the engine's refusal into the runner's refusal; the code is the shared one.
$guard = function (callable $f): callable {
    return function (array $step) use ($f) {
        try {
            return $f($step);
        } catch (LedgerException $e) {
            throw new HostRefusal($e->errorCode, $e->getMessage());
        }
    };
};
// The sale and purchase adapters name lines by role; the case does too.
$byRole = function ($sc, array $entries, array $roles): array {
    $out = [];
    foreach ($entries as $e) {
        $lines = [];
        foreach ($e['lines'] as $ln) {
            $role = null;
            foreach ($roles as $r) {
                if (($sc->accountByRole($r)['id'] ?? null) === $ln['account']) {
                    $role = $r;
                }
            }
            $lines[] = [$role, $ln['debit'], $ln['credit']];
        }
        $out[] = ['lines' => $lines];
    }
    return $out;
};
$byAccount = function (array $entries): array {
    return array_map(fn ($e) => ['lines' => array_map(fn ($ln) => [$ln['account'], $ln['debit'], $ln['credit']], $e['lines'])], $entries);
};

$ops = [
    'start' => function (array $accounts) use (&$books) {
        $books = new Ledger();
        foreach ($accounts as $a) {
            $books->addAccount($a);
        }
    },
    'add_account' => $guard(function ($s) use ($view) {
        $view($s)->addAccount($s['account']);
    }),
    'add_company' => $guard(function ($s) use (&$books) {
        $books->addCompany($s['company_def']);
    }),
    'count_entries' => fn ($s) => count($view($s)->export('XXX')['journals']),
    'check_trial_balance' => function ($s) use ($view) {
        $r = $view($s)->trialBalance($s['as_of'] ?? null, $s['include_zero'] ?? false);
        $balances = [];
        foreach ($r['rows'] as $row) {
            $balances[$row['code']] = $row['balance'];
        }
        return ['balances' => $balances, 'balanced' => $r['balanced']];
    },
    'check_sale_entries' => $guard(function ($s) use ($view, $byRole) {
        $sc = $view($s);
        $made = $s['kind'] === 'sale' ? Sale::entries($sc, $s['document']) : Sale::returnEntries($sc, $s['document']);
        return $byRole($sc, $made, ['receivable', 'revenue', 'returns', 'tax_payable', 'shipping', 'cogs', 'inventory']);
    }),
    'check_purchase_entries' => $guard(function ($s) use ($view, $byRole) {
        $sc = $view($s);
        $made = $s['kind'] === 'purchase' ? Purchase::entries($sc, $s['document']) : Purchase::returnEntries($sc, $s['document']);
        return $byRole($sc, $made, ['inventory', 'payable']);
    }),
    'check_payment_entries' => $guard(fn ($s) => $byAccount(Payment::entries($view($s), $s['kind'], $s['document']))),
    'check_cash_entries' => $guard(fn ($s) => $byAccount(Cash::entries($view($s), $s['kind'], $s['document']))),
    'sync_sale' => $guard(function ($s) use ($view) {
        $sc = $view($s);
        $made = $s['kind'] === 'sale' ? Sale::entries($sc, $s['document']) : Sale::returnEntries($sc, $s['document']);
        return $sc->documents()->sync($s['kind'] === 'sale' ? 'sales' : 'sale_returns', (string) $s['id'], $s['revision'], $made);
    }),
    'sync_purchase' => $guard(function ($s) use ($view) {
        $sc = $view($s);
        $made = $s['kind'] === 'purchase' ? Purchase::entries($sc, $s['document']) : Purchase::returnEntries($sc, $s['document']);
        return $sc->documents()->sync($s['kind'] === 'purchase' ? 'purchases' : 'purchase_returns', (string) $s['id'], $s['revision'], $made);
    }),
    'sync_payment' => $guard(function ($s) use ($view) {
        $sc = $view($s);
        return $sc->documents()->sync(Payment::documentKind($s['kind']), (string) $s['id'], $s['revision'], Payment::entries($sc, $s['kind'], $s['document']));
    }),
    'sync_cash' => $guard(function ($s) use ($view) {
        $sc = $view($s);
        return $sc->documents()->sync(Cash::documentKind($s['kind']), Cash::documentId($s['kind'], $s['document'], (string) $s['id']), $s['revision'], Cash::entries($sc, $s['kind'], $s['document']));
    }),
    'sync_document' => $guard(fn ($s) => $view($s)->documents()->sync($s['kind'], (string) $s['id'], $s['revision'], $s['entries'])),
    'delete_document' => $guard(fn ($s) => $view($s)->documents()->delete($s['kind'], (string) $s['id'])),
];

// Self-test of the runner: with this variable set the host reports no counts, and the runner must say so.
if (getenv('OAB_HOST_RUNNER_BREAK') === '1') {
    $ops['sync_document'] = fn ($s) => [];
}

$runner = new HostRunner($ops);
$report = $runner->runFolder(__DIR__ . '/../../spec/conformance/cases', $argv[1] ?? '');
foreach ($report['passed'] as $id) {
    echo "ok   $id\n";
}
foreach ($report['failed'] as $id => $diffs) {
    echo "FAIL $id\n";
    foreach ($diffs as $d) {
        echo "       $d\n";
    }
}
echo "\nhost runner: " . count($report['passed']) . ' passed, ' . count($report['failed']) . ' failed, ' . count($report['skipped']) . " outside the document suite\n";
exit($report['failed'] ? 1 : 0);
