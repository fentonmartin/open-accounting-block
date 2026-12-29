<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Storage;

/** Picks a driver from a DSN: 'mysql:...' gives MySQL, anything else SQLite. */
final class Storage
{
    public static function fromDsn(string $dsn, ?string $user = null, ?string $password = null): Driver
    {
        return str_starts_with($dsn, 'mysql:') ? new MysqlDriver($dsn, $user, $password) : new SqliteDriver($dsn);
    }
}
