<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Storage;

use PDO;

/** The default store: one SQLite file, or memory. Statements are used as written. */
final class SqliteDriver implements Driver
{
    public function __construct(private string $dsn = 'sqlite::memory:')
    {
    }

    public function name(): string
    {
        return 'sqlite';
    }

    public function open(): Connection
    {
        $db = new Connection($this, $this->dsn);
        $this->foreignKeys($db, true);
        return $db;
    }

    public function translate(string $sql): string
    {
        return $sql;
    }

    public function columns(PDO $db, string $table): array
    {
        return array_map(fn ($r) => $r['name'], $db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC));
    }

    public function foreignKeys(PDO $db, bool $on): void
    {
        $db->exec('PRAGMA foreign_keys = ' . ($on ? 'ON' : 'OFF'));
    }

    public function ddlSkippable(\PDOException $e, string $sql): bool
    {
        return false;
    }
}
