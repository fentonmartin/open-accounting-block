<?php
declare(strict_types=1);

// Settings of the ledger adapter. Publish this file to config/ledger.php of the host application.
return [
    // Where the books live: a SQLite DSN (sqlite:/path/books.sqlite) or a MySQL DSN (mysql:host=...;dbname=...).
    'dsn' => getenv('OAB_DSN') ?: 'sqlite::memory:',
    'user' => getenv('OAB_DB_USER') ?: null,
    'password' => getenv('OAB_DB_PASSWORD') ?: null,

    // Company that receives the entries when an event names none. null = the default company.
    'company' => null,

    // Event classes the host wants forwarded. Each must implement OpenAccountingBlock\Laravel\DocumentEvent.
    'events' => [],
];
