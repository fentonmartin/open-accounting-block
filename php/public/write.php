<?php
declare(strict_types=1);

// HTTP handler for the write side of the web app (src/WebWrite.php). OFF by default: 403 until a token is set.
//   OAB_API_WRITE_TOKEN  a person's token, different from the read token; never give it to an assistant
//   OAB_API_DB           path of the SQLite file that holds the ledger (default: ledger.sqlite next to this file)

require __DIR__ . '/../tests/bootstrap.php';

use OpenAccountingBlock\Ledger;
use OpenAccountingBlock\WebWrite;

$token = getenv('OAB_API_WRITE_TOKEN') ?: null;
$headers = [];
foreach (getallheaders() ?: [] as $k => $v) {
    $headers[strtolower((string) $k)] = (string) $v;
}
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if ($token === null) {
    $res = ['status' => 403, 'body' => ['error' => 'write_off']];
} else {
    $body = json_decode((string) file_get_contents('php://input'), true);
    $ledger = new Ledger('sqlite:' . (getenv('OAB_API_DB') ?: __DIR__ . '/ledger.sqlite'));
    $res = WebWrite::handle($ledger, $token, $_SERVER['REQUEST_METHOD'] ?? 'POST', $headers, is_array($body) ? $body : []);
}
http_response_code($res['status']);
echo json_encode($res['body'], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
