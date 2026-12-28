<?php
declare(strict_types=1);

// Tiny HTTP handler for the sync contract (spec/sync.md). OFF by default: it answers 403 until a secret is set.
//   OAB_SYNC_SECRET  shared secret, sent by the other side in the X-Sync-Secret header
//   OAB_SYNC_DB      path of the SQLite file that holds the ledger (default: ledger.sqlite next to this file)
//   OAB_SYNC_COMPANY company id (default: the default company)
// Requests: ?op=changes&since=N&for=NAME&limit=N | POST ?op=apply[&dry_run=1] | ?op=snapshot | ?op=health

require __DIR__ . '/../tests/bootstrap.php';

use OpenAccountingBlock\Ledger;
use OpenAccountingBlock\Sync;

$secret = getenv('OAB_SYNC_SECRET') ?: null;
$headers = [];
foreach (getallheaders() ?: [] as $k => $v) {
    $headers[strtolower((string) $k)] = (string) $v;
}
$ledger = new Ledger('sqlite:' . (getenv('OAB_SYNC_DB') ?: __DIR__ . '/ledger.sqlite'));
$books = getenv('OAB_SYNC_COMPANY') ? $ledger->company((string) getenv('OAB_SYNC_COMPANY')) : $ledger;
$res = Sync::handle($secret === null ? $ledger : $books, $secret, $_SERVER['REQUEST_METHOD'] ?? 'GET', $headers, array_map('strval', $_GET), (string) file_get_contents('php://input'));
http_response_code($res['status']);
header('Content-Type: application/json');
echo json_encode($res['body'], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
