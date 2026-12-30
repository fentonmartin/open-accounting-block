<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Storage;

use PDO;
use PDOStatement;

/** A PDO that passes every statement through its driver. For SQLite the statement is unchanged. */
final class Connection extends PDO
{
    private Driver $driver;

    public function __construct(Driver $driver, string $dsn, ?string $user = null, ?string $password = null)
    {
        parent::__construct($dsn, $user, $password);
        $this->driver = $driver;
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function driver(): Driver
    {
        return $this->driver;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare($this->driver->translate($query), $options);
    }

    public function exec(string $statement): int|false
    {
        $sql = $this->driver->translate($statement);
        // MySQL commits the open transaction on any CREATE TABLE, even one that finds the table already there. A table
        // made lazily inside a transaction is therefore looked up first and left alone when it exists.
        if ($this->inTransaction() && preg_match('/^\s*CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`?(\w+)`?/i', $sql, $m) === 1 && $this->driver->columns($this, $m[1]) !== []) {
            return 0;
        }
        try {
            return parent::exec($sql);
        } catch (\PDOException $e) {
            if ($this->driver->ddlSkippable($e, $sql)) {
                return 0;
            }
            throw $e;
        }
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $sql = $this->driver->translate($query);
        return $fetchMode === null ? parent::query($sql) : parent::query($sql, $fetchMode, ...$fetchModeArgs);
    }
}
