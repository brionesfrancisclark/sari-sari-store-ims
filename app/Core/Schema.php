<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Creates the store's tables in an empty database, or brings an existing one up to date with the
 * files in database/migrations. Existing data is never deleted. Used by tools/install-db.php (the
 * store computer) and tools/cloud-schema.php / tools/cloud-migrate.php (the cloud database).
 *
 * The cloud database is TiDB (MySQL-compatible). There every table is created with
 * AUTO_ID_CACHE=1, so new record numbers count up one by one as in MariaDB, and CHECK rules are
 * switched on when the account may do so. A CHECK rule written as CASE ... END is given to TiDB as
 * "(CASE ... END) = 1" (the same rule). TiDB refuses a CHECK rule on a column that a FOREIGN KEY
 * also uses (MariaDB allows it): such a rule is left out and reported, and the system's own checks
 * (which run before every save) still apply it.
 */
final class Schema
{
    /** The tables every version of the database has: finding them means "already installed". */
    public const APP_TABLES = ['admin', 'categories', 'products', 'restocks', 'restock_items', 'sales', 'sale_items', 'stock_movements'];

    /**
     * Whether the tables already have what a database update adds: one thing each update creates.
     * A new file in database/migrations needs its entry here too.
     */
    private const MARKERS = [
        '0001_product_images_and_purchase_price' => ['products', 'image_path'],
        '0002_stock_in_out_and_directions' => ['restocks', 'purchased_on'],
        '0003_sale_notes_and_unit_cost' => ['sales', 'notes'],
        '0004_theme_and_password_recovery' => ['admin', 'theme'],
        '0005_customers_utang_payments_expenses' => ['sales', 'customer_id'],
        '0006_cigarettes_category' => ['products', 'brand'],
        '0007_returns_and_repacks' => ['stock_movements', 'conversion_id'],
        '0008_cloud_sessions_images_settings' => ['product_images', 'sha256'],
    ];

    /**
     * Creates or updates the tables in the database $pdo is using. $seed adds the default categories
     * to a new database. Returns what was done, one line each.
     *
     * @return list<string>
     */
    public static function install(PDO $pdo, bool $seed = true): array
    {
        $done = [];
        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($database === '') {
            throw new RuntimeException('No database is selected.');
        }
        $tidb = self::isTiDB($pdo);
        if ($tidb) {
            $done[] = self::enableTiDBChecks($pdo);
        }
        self::exec($pdo, 'CREATE TABLE IF NOT EXISTS schema_migrations (
            version     VARCHAR(100) NOT NULL,
            applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (version)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', $tidb, $done);

        $migrations = glob(APP_ROOT . '/database/migrations/*.sql') ?: [];
        sort($migrations);
        $present = array_values(array_intersect(self::APP_TABLES, $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)));

        if ($present === []) {
            self::runFile($pdo, APP_ROOT . '/database/schema.sql', $tidb, $done);
            if ($seed) {
                self::runFile($pdo, APP_ROOT . '/database/seed.sql', $tidb, $done);
            }
            // schema.sql is always the full current design, so it already includes every update.
            foreach ($migrations as $file) {
                self::markApplied($pdo, basename($file, '.sql'));
            }
            $created = count($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)) - 1;   // all but schema_migrations
            $done[] = "Created {$created} tables" . ($seed ? ' and the default categories.' : '.');
            return array_values(array_filter($done));
        }
        if (count($present) !== count(self::APP_TABLES)) {
            throw new RuntimeException('Only some tables exist (' . implode(', ', $present) . "), so the database '{$database}' looks half-installed. "
                . 'If it holds nothing you need, delete that database and run this again.');
        }

        $applied = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        if ($applied === []) {
            // Tables but no record of updates: the database was made some other way, e.g. schema.sql
            // imported in phpMyAdmin. Record the updates its tables already have instead of re-running them.
            foreach ($migrations as $file) {
                $version = basename($file, '.sql');
                if (self::migrationPresent($pdo, $database, $version)) {
                    self::markApplied($pdo, $version);
                    $applied[] = $version;
                }
            }
            if ($applied !== []) {
                $done[] = 'Recorded ' . count($applied) . ' database updates the tables already have (the database was made without this tool).';
            }
        }
        $pending = array_values(array_filter($migrations, static fn (string $f): bool => !in_array(basename($f, '.sql'), $applied, true)));
        foreach ($pending as $file) {
            self::runFile($pdo, $file, $tidb, $done);
            self::markApplied($pdo, basename($file, '.sql'));
            $done[] = 'Applied database update ' . basename($file);
        }
        $done[] = $pending === [] ? 'The database is already up to date.' : 'The database is now up to date. Your data was kept.';
        return array_values(array_filter($done));
    }

    /** Whether the database server is TiDB (the cloud database) rather than MariaDB or MySQL. */
    public static function isTiDB(PDO $pdo): bool
    {
        return stripos((string) $pdo->query('SELECT VERSION()')->fetchColumn(), 'tidb') !== false;
    }

    /**
     * Runs an .sql file: whole-line comments are skipped, and each ";" that ends a line ends a statement.
     *
     * @param list<string> $done
     */
    public static function runFile(PDO $pdo, string $file, bool $tidb = false, array &$done = []): void
    {
        $lines = explode("\n", str_replace("\r\n", "\n", (string) file_get_contents($file)));
        $lines = array_filter($lines, static fn (string $line): bool => !str_starts_with(ltrim($line), '--'));
        foreach (preg_split('/;\s*$/m', implode("\n", $lines)) as $statement) {
            if (trim($statement) !== '') {
                self::exec($pdo, $statement, $tidb, $done);
            }
        }
    }

    /** @param list<string> $done */
    private static function exec(PDO $pdo, string $statement, bool $tidb, array &$done): void
    {
        if ($tidb && preg_match('/^\s*CREATE\s+TABLE\b/i', $statement) === 1) {
            // Record numbers one by one, like MariaDB (TiDB otherwise hands them out in blocks).
            $statement = rtrim($statement) . ' AUTO_ID_CACHE=1';
        }
        for ($try = 0; ; $try++) {
            try {
                $pdo->exec($statement);
                return;
            } catch (PDOException $e) {
                $code = $e->errorInfo[1] ?? null;
                if (!$tidb || $try > 40 || !in_array($code, [3812, 3823], true)
                    || preg_match("/check constraint '([A-Za-z0-9_]+)'/", $e->getMessage(), $m) !== 1) {
                    throw $e;
                }
                if ($code === 3812) {
                    // 3812: TiDB wants a true/false expression; "(CASE ... END) = 1" is the same rule.
                    $changed = self::changeConstraint($statement, $m[1], static fn (string $expr): string => "({$expr}) = 1");
                } else {
                    // 3823: TiDB does not allow this CHECK rule next to a foreign key on the same column.
                    $changed = self::changeConstraint($statement, $m[1], null);
                    $done[] = "Note: the database rule {$m[1]} is checked by the system itself before every save "
                        . '(TiDB does not allow it next to a foreign key).';
                }
                if ($changed === null) {
                    throw $e;
                }
                $statement = $changed;
            }
        }
    }

    /**
     * The CREATE TABLE statement with the CHECK rule $name changed: $wrap gets the rule's expression
     * and returns the new one; null leaves the rule out (with its comma). Null if it is not found.
     */
    public static function changeConstraint(string $statement, string $name, ?callable $wrap): ?string
    {
        if (preg_match('/,\s*CONSTRAINT\s+`?' . preg_quote($name, '/') . '`?\s+CHECK\s*\(/i', $statement, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $start = $m[0][1];
        $open = $start + strlen($m[0][0]);   // just after the "(" of CHECK (
        $depth = 1;
        $i = $open;
        $quote = null;
        for ($length = strlen($statement); $i < $length && $depth > 0; $i++) {
            $char = $statement[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === "'" || $char === '"') {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            }
        }
        if ($depth !== 0) {
            return null;
        }
        if ($wrap === null) {
            return substr($statement, 0, $start) . substr($statement, $i);
        }
        $expression = substr($statement, $open, $i - 1 - $open);
        return substr($statement, 0, $open) . $wrap($expression) . substr($statement, $i - 1);
    }

    /** Switches on CHECK rules in TiDB (off by default there). Returns a note when the account may not. */
    private static function enableTiDBChecks(PDO $pdo): string
    {
        try {
            if ((string) $pdo->query("SELECT @@GLOBAL.tidb_enable_check_constraint")->fetchColumn() !== '1') {
                $pdo->exec('SET GLOBAL tidb_enable_check_constraint = ON');
            }
            return '';
        } catch (PDOException $e) {
            return 'Note: this TiDB account may not switch on CHECK rules (' . $e->getMessage() . '); '
                . 'the system\'s own checks, which run before every save, still apply them.';
        }
    }

    public static function migrationPresent(PDO $pdo, string $database, string $version): bool
    {
        if (!isset(self::MARKERS[$version])) {
            return false;
        }
        [$table, $column] = self::MARKERS[$version];
        $found = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name = ?');
        $found->execute([$database, $table, $column]);
        return (int) $found->fetchColumn() === 1;
    }

    private static function markApplied(PDO $pdo, string $version): void
    {
        $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$version]);
    }
}
