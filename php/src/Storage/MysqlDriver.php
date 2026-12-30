<?php
declare(strict_types=1);

namespace OpenAccountingBlock\Storage;

use PDO;

/**
 * Optional store: MySQL 5.7+ or MariaDB 10.3+ through PDO. The engine's SQLite-style statements are rewritten:
 * upserts, ignore-inserts, the reserved word key, column types (text keys become VARCHAR(191), integers BIGINT),
 * inline foreign keys become table-level ones, partial indexes become plain ones (a unique index already allows
 * many NULLs, which is what the partial one meant), and tables use InnoDB with a binary collation so keys stay
 * case-sensitive as in SQLite.
 *
 * Status: the conformance suite (279 cases) passes on MariaDB 11.4.5. Not yet run on MySQL 5.7 or 8.
 */
final class MysqlDriver implements Driver
{
    /** Columns that hold free text and are never keys. */
    private const LONG = ['memo', 'payload', 'checks', 'description', 'value', 'amend_reason', 'reason'];

    public function __construct(private string $dsn, private ?string $user = null, private ?string $password = null)
    {
    }

    public function name(): string
    {
        return 'mysql';
    }

    public function open(): Connection
    {
        $dsn = stripos($this->dsn, 'charset=') === false ? rtrim($this->dsn, ';') . ';charset=utf8mb4' : $this->dsn;
        $db = new Connection($this, $dsn, $this->user, $this->password);
        $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $db->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
        $db->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        return $db;
    }

    public function translate(string $sql): string
    {
        $t = trim($sql);
        if (preg_match('/^PRAGMA foreign_keys\s*=\s*(ON|OFF)$/i', $t, $m) === 1) {
            return 'SET FOREIGN_KEY_CHECKS = ' . (strtoupper($m[1]) === 'ON' ? '1' : '0');
        }
        $sql = preg_replace('/^(\s*)INSERT OR IGNORE\b/i', '$1INSERT IGNORE', $sql);
        $sql = preg_replace('/^(\s*)INSERT OR REPLACE\b/i', '$1REPLACE', $sql);
        $sql = preg_replace('/ON CONFLICT\s*\([^)]*\)\s*DO UPDATE SET/', 'ON DUPLICATE KEY UPDATE', $sql);
        $sql = preg_replace('/\bexcluded\.(\w+)/', 'VALUES($1)', $sql);
        $sql = $this->quoteKey($sql);
        // SQLite lists the pending entries in the order they were stored (rowid); here an auto-increment column keeps that order.
        $sql = preg_replace('/ORDER BY rowid\b/', 'ORDER BY seq', $sql);
        if (preg_match('/^\s*CREATE\s+TABLE\b/i', $sql) === 1) {
            return $this->createTable($sql);
        }
        if (preg_match('/^\s*CREATE\s+(UNIQUE\s+)?INDEX\b/i', $sql) === 1) {
            $sql = preg_replace('/\bIF NOT EXISTS\s+/i', '', $sql);
            return preg_replace('/\s+WHERE\s+[^()]*$/i', '', $sql);
        }
        if (preg_match('/^\s*ALTER\s+TABLE\b/i', $sql) === 1) {
            return $this->types($sql);
        }
        return $sql;
    }

    public function columns(PDO $db, string $table): array
    {
        $st = $db->prepare('SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position');
        $st->execute([$table]);
        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    public function foreignKeys(PDO $db, bool $on): void
    {
        $db->exec('SET FOREIGN_KEY_CHECKS = ' . ($on ? '1' : '0'));
    }

    /** Error 1061 is "duplicate key name": the index is already there. */
    public function ddlSkippable(\PDOException $e, string $sql): bool
    {
        return preg_match('/^\s*CREATE\s+(UNIQUE\s+)?INDEX\b/i', $sql) === 1 && (int) ($e->errorInfo[1] ?? 0) === 1061;
    }

    /** `key` and `lines` are reserved in MySQL and MariaDB; quote them outside string literals. */
    private function quoteKey(string $sql): string
    {
        $parts = preg_split("/('(?:[^']|'')*')/", $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $p) {
            if ($i % 2 === 0) {
                $parts[$i] = preg_replace('/(?<!`)\b(key|lines)\b(?!`)/', '`$1`', $p);
            }
        }
        return implode('', $parts);
    }

    private function createTable(string $sql): string
    {
        $fks = [];
        $sql = preg_replace_callback(
            '/(\w+)(\s+[A-Za-z]+(?:\(\d+\))?[^,()]*?)\s+REFERENCES\s+(\w+)\((\w+)\)(\s+ON DELETE CASCADE)?/',
            function (array $m) use (&$fks): string {
                $fks[] = "FOREIGN KEY ($m[1]) REFERENCES $m[3]($m[4])" . ($m[5] ?? '');
                return $m[1] . $m[2];
            },
            $sql
        );
        $sql = $this->types($sql);
        if (preg_match('/^\s*CREATE\s+TABLE\s+(IF NOT EXISTS\s+)?sync_pending\b/i', $sql) === 1) {
            $fks[] = 'seq BIGINT NOT NULL AUTO_INCREMENT, UNIQUE KEY sync_pending_seq (seq)';
        }
        if ($fks !== []) {
            $sql = preg_replace('/\)\s*$/', ', ' . implode(', ', $fks) . ')', rtrim($sql));
        }
        return rtrim($sql) . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin';
    }

    private function types(string $sql): string
    {
        $sql = str_replace('INTEGER PRIMARY KEY AUTOINCREMENT', 'BIGINT AUTO_INCREMENT PRIMARY KEY', $sql);
        $sql = preg_replace('/\bINTEGER\b/', 'BIGINT', $sql);
        return preg_replace_callback('/(`?\w+`?)(\s+)TEXT\b/', fn (array $m) => in_array(trim($m[1], '`'), self::LONG, true) ? $m[0] : $m[1] . $m[2] . 'VARCHAR(191)', $sql);
    }
}
