<?php
declare(strict_types=1);

namespace OpenAccountingBlock;

use OpenAccountingBlock\Storage\Connection;
use OpenAccountingBlock\Storage\Driver;
use OpenAccountingBlock\Storage\SqliteDriver;
use PDO;

/**
 * Companies, and the storage layout that makes every row belong to one of them.
 *
 * A ledger always has the company 'default', so a single-company ledger works as it always did. install() creates the
 * tables, and upgrades a database made before companies existed in place: columns are added, every old row is given to
 * 'default', and uniqueness of code, role and key moves from the whole database to one company. Nothing is lost.
 */
final class Companies
{
    public const DEFAULT_ID = 'default';

    private const ACCOUNTS = <<<'SQL'
CREATE TABLE %s (
  id TEXT PRIMARY KEY, company_id TEXT NOT NULL DEFAULT 'default' REFERENCES companies(id),
  code TEXT NOT NULL, name TEXT NOT NULL, type TEXT NOT NULL,
  posting INTEGER NOT NULL, parent TEXT REFERENCES accounts(id), role TEXT,
  active INTEGER NOT NULL DEFAULT 1, tax_code TEXT, updated_at TEXT,
  UNIQUE (company_id, code)
)
SQL;
    private const JOURNALS = <<<'SQL'
CREATE TABLE %s (
  seq INTEGER PRIMARY KEY AUTOINCREMENT, company_id TEXT NOT NULL DEFAULT 'default' REFERENCES companies(id),
  id TEXT NOT NULL UNIQUE, key TEXT NOT NULL, date TEXT NOT NULL,
  status TEXT NOT NULL, memo TEXT, reference TEXT, source_kind TEXT, source_id TEXT, source_revision INTEGER,
  reverses TEXT REFERENCES journals(id), amends TEXT REFERENCES journals(id), amend_reason TEXT, origin TEXT, link TEXT,
  created_at TEXT, updated_at TEXT,
  UNIQUE (company_id, key)
)
SQL;
    private const SETTINGS = 'CREATE TABLE %s (company_id TEXT NOT NULL DEFAULT \'default\', name TEXT NOT NULL, value TEXT, PRIMARY KEY (company_id, name))';

    private const LINES = <<<'SQL'
CREATE TABLE IF NOT EXISTS lines (
  journal_id TEXT NOT NULL REFERENCES journals(id) ON DELETE CASCADE, n INTEGER NOT NULL,
  account TEXT NOT NULL REFERENCES accounts(id), debit INTEGER NOT NULL, credit INTEGER NOT NULL, memo TEXT,
  PRIMARY KEY (journal_id, n)
)
SQL;

    /** Create or upgrade the schema. Safe to call on every open. */
    public static function install(PDO $db): void
    {
        $db->exec('CREATE TABLE IF NOT EXISTS companies (id TEXT PRIMARY KEY, name TEXT NOT NULL, currency TEXT, active INTEGER NOT NULL DEFAULT 1)');
        $db->prepare('INSERT OR IGNORE INTO companies (id, name, currency, active) VALUES (?, ?, NULL, 1)')->execute([self::DEFAULT_ID, 'Default company']);
        $old = [];
        foreach (['accounts' => self::ACCOUNTS, 'journals' => self::JOURNALS, 'settings' => self::SETTINGS] as $table => $ddl) {
            $cols = self::columns($db, $table);
            if ($cols === []) {
                $db->exec(sprintf($ddl, $table));
            } elseif (!in_array('company_id', $cols, true)) {
                $old[$table] = [$ddl, $cols];
            }
        }
        if ($old !== []) {
            self::migrate($db, $old);
        }
        if (!in_array('link', self::columns($db, 'journals'), true)) {
            $db->exec('ALTER TABLE journals ADD COLUMN link TEXT');
        }
        $db->exec(self::LINES);
        $db->exec('CREATE INDEX IF NOT EXISTS lines_account ON lines(account)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS accounts_role ON accounts(company_id, role) WHERE role IS NOT NULL');
    }

    /** Rebuild tables that predate companies, copying every row into the default company. */
    private static function migrate(PDO $db, array $old): void
    {
        self::driver($db)->foreignKeys($db, false);
        $db->beginTransaction();
        try {
            foreach ($old as $table => [$ddl, $cols]) {
                $new = $table . '_new';
                $db->exec(sprintf($ddl, $new));
                $keep = array_values(array_intersect($cols, self::columns($db, $new)));
                $list = implode(', ', $keep);
                $db->exec("INSERT INTO $new ($list) SELECT $list FROM $table");
                $db->exec("DROP TABLE $table");
                $db->exec("ALTER TABLE $new RENAME TO $table");
            }
            $db->commit();
        } catch (\Throwable $t) {
            $db->rollBack();
            throw $t;
        } finally {
            self::driver($db)->foreignKeys($db, true);
        }
    }

    /** @return string[] */
    private static function columns(PDO $db, string $table): array
    {
        return self::driver($db)->columns($db, $table);
    }

    private static function driver(PDO $db): Driver
    {
        return $db instanceof Connection ? $db->driver() : new SqliteDriver();
    }

    /** @param array{id:string,name:string,currency?:?string,active?:bool} $c */
    public static function add(PDO $db, array $c): string
    {
        $id = $c['id'] ?? null;
        if (!is_string($id) || preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $id) !== 1) {
            throw new LedgerException('bad_company', 'a company needs an id of letters, digits, dot, dash or underscore');
        }
        if (!isset($c['name']) || !is_string($c['name']) || trim($c['name']) === '') {
            throw new LedgerException('bad_company', 'a company needs a name');
        }
        $cur = $c['currency'] ?? null;
        if ($cur !== null && (!is_string($cur) || preg_match('/^[A-Z]{3}$/', $cur) !== 1)) {
            throw new LedgerException('bad_company', 'currency is a three-letter code such as IDR');
        }
        if (self::exists($db, $id)) {
            throw new LedgerException('duplicate_company', "company $id already exists");
        }
        $db->prepare('INSERT INTO companies (id, name, currency, active) VALUES (?, ?, ?, ?)')
            ->execute([$id, $c['name'], $cur, ($c['active'] ?? true) ? 1 : 0]);
        return $id;
    }

    public static function exists(PDO $db, string $id): bool
    {
        $s = $db->prepare('SELECT 1 FROM companies WHERE id = ?');
        $s->execute([$id]);
        return (bool) $s->fetchColumn();
    }

    /** @return array<int,array{id:string,name:string,currency:?string,active:bool}> */
    public static function all(PDO $db): array
    {
        return array_map(
            fn ($r) => ['id' => $r['id'], 'name' => $r['name'], 'currency' => $r['currency'], 'active' => (bool) $r['active']],
            $db->query('SELECT * FROM companies ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)
        );
    }
}
