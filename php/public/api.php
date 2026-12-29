<?php
declare(strict_types=1);

// HTTP handler for the read-only JSON API (src/WebApi.php). OFF by default: it answers 403 until a token is set.
//   OAB_API_TOKEN  shared token, sent as "Authorization: Bearer <token>" (or X-Api-Token)
//   OAB_API_DB     path of the SQLite file that holds the ledger (default: ledger.sqlite next to this file)

require __DIR__ . '/../tests/bootstrap.php';

use OpenAccountingBlock\Ledger;
use OpenAccountingBlock\WebApi;

$token = getenv('OAB_API_TOKEN') ?: null;
$headers = [];
foreach (getallheaders() ?: [] as $k => $v) {
    $headers[strtolower((string) $k)] = (string) $v;
}
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if ($token === null) {
    $res = ['status' => 403, 'body' => ['error' => 'api_off']];
} else {
    $ledger = new Ledger('sqlite:' . (getenv('OAB_API_DB') ?: __DIR__ . '/ledger.sqlite'));
    $res = WebApi::handle($ledger, $token, $_SERVER['REQUEST_METHOD'] ?? 'GET', $headers, array_map('strval', $_GET));
}
http_response_code($res['status']);
echo json_encode($res['body'], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
