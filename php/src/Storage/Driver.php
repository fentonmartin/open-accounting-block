<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Storage;

use PDO;

/**
 * Where the ledger keeps its rows. The engine writes one dialect of SQL (the SQLite one); a driver opens the
 * connection and rewrites each statement for its own database, so the rules live in one place and only the
 * spelling differs. Behaviour must be identical: exact integer amounts, unique keys, all-or-nothing transactions.
 */
interface Driver
{
    /** Short name: 'sqlite' or 'mysql' (MariaDB uses 'mysql'). */
    public function name(): string;

    /** Open a connection that sends every statement through translate(). */
    public function open(): Connection;

    /** Rewrite one statement written in the engine's dialect. */
    public function translate(string $sql): string;

    /** Column names of a table, empty when the table does not exist. @return string[] */
    public function columns(PDO $db, string $table): array;

    /** Switch foreign key checks on or off for this connection. */
    public function foreignKeys(PDO $db, bool $on): void;

    /** Run a schema statement; true when it was skipped because the object already exists (MySQL has no IF NOT EXISTS for indexes). */
    public function ddlSkippable(\PDOException $e, string $sql): bool;
}
