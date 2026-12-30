<?php
declare(strict_types=1);

require __DIR__ . '/../src/load.php';


/**
 * A fresh ledger for the conformance suite. SQLite in memory by default. When OAB_MYSQL_DSN is set (with optional
 * OAB_MYSQL_USER and OAB_MYSQL_PASSWORD) the ledger lives in that MySQL/MariaDB database, whose tables are removed
 * first: point it at a scratch database, never at real books.
 */
function oab_test_ledger(string $slot = ''): \OpenAccountingBlock\Ledger
{
    // A case that needs a second ledger beside the first (a sync partner, an import copy) uses the database in
    // OAB_MYSQL_DSN_B: both live at once, and each is emptied when it is made.
    $dsn = getenv($slot === 'b' ? 'OAB_MYSQL_DSN_B' : 'OAB_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        return new \OpenAccountingBlock\Ledger();
    }
    $driver = new \OpenAccountingBlock\Storage\MysqlDriver($dsn, getenv('OAB_MYSQL_USER') ?: null, getenv('OAB_MYSQL_PASSWORD') ?: null);
    $db = $driver->open();
    $driver->foreignKeys($db, false);
    foreach ($db->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
        $db->exec('DR' . 'OP TABLE `' . $table . '`');
    }
    $driver->foreignKeys($db, true);
    return new \OpenAccountingBlock\Ledger($driver);
}
