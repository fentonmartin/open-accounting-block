<?php
declare(strict_types=1);

require __DIR__ . '/../src/LedgerException.php';
require __DIR__ . '/../src/Money.php';
require __DIR__ . '/../src/Storage/Driver.php';
require __DIR__ . '/../src/Storage/Connection.php';
require __DIR__ . '/../src/Storage/SqliteDriver.php';
require __DIR__ . '/../src/Storage/MysqlDriver.php';
require __DIR__ . '/../src/Storage/Storage.php';
require __DIR__ . '/../src/Companies.php';
require __DIR__ . '/../src/PostingPolicy.php';
require __DIR__ . '/../src/ChartMaps.php';
require __DIR__ . '/../src/Rates.php';
require __DIR__ . '/../src/Consolidation.php';
require __DIR__ . '/../src/Documents.php';
require __DIR__ . '/../src/Sale.php';
require __DIR__ . '/../src/Purchase.php';
require __DIR__ . '/../src/Payment.php';
require __DIR__ . '/../src/Cash.php';
require __DIR__ . '/../src/Costing/MovingAverage.php';
require __DIR__ . '/../src/Costing/Fifo.php';
require __DIR__ . '/../src/Costing/BatchSerial.php';
require __DIR__ . '/../src/Costing/PostedCost.php';
require __DIR__ . '/../src/Costing/Oversold.php';
require __DIR__ . '/../src/Costing/Trace.php';
require __DIR__ . '/../src/Costing/CostMethod.php';
require __DIR__ . '/../src/Tax.php';
require __DIR__ . '/../src/Reports.php';
require __DIR__ . '/../src/SaleProfit.php';
require __DIR__ . '/../src/BusinessOverview.php';
require __DIR__ . '/../src/YearClose.php';
require __DIR__ . '/../src/Assets.php';
require __DIR__ . '/../src/Health.php';
require __DIR__ . '/../src/HealthAdvice.php';
require __DIR__ . '/../src/HealthNightly.php';
require __DIR__ . '/../src/Repair.php';
require __DIR__ . '/../src/BankAccounts.php';
require __DIR__ . '/../src/Reconciliation.php';
require __DIR__ . '/../src/Exchange.php';
require __DIR__ . '/../src/Approvals.php';
require __DIR__ . '/../src/Sync.php';
require __DIR__ . '/../src/Tables.php';
require __DIR__ . '/../src/AgentTools.php';
require __DIR__ . '/../src/WebApi.php';
require __DIR__ . '/../src/WebWrite.php';
require __DIR__ . '/../src/CompanyBooks.php';
require __DIR__ . '/../src/Ledger.php';

/**
 * A fresh ledger for the conformance suite. SQLite in memory by default. When OAB_MYSQL_DSN is set (with optional
 * OAB_MYSQL_USER and OAB_MYSQL_PASSWORD) the ledger lives in that MySQL/MariaDB database, whose tables are removed
 * first: point it at a scratch database, never at real books.
 */
function oab_test_ledger(): \OpenAccountingBlock\Ledger
{
    $dsn = getenv('OAB_MYSQL_DSN');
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
