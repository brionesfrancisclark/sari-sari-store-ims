<?php

declare(strict_types=1);

/*
 * Sets up or updates the store database on this computer. Safe to run at any time:
 * existing data is never deleted.
 *
 *   0. No app/config.php yet (a copy from GitHub never has one: it holds the database password)?
 *      Makes it from app/config.example.php, with a new random password for this computer.
 *   1. Creates the database and the app's own MariaDB user (password from app/config.php).
 *      The user can only read and write the store's data, nothing else.
 *   2. New database: creates the tables (database/schema.sql) and the default categories
 *      (database/seed.sql). Existing database: applies the updates in database/migrations
 *      that it has not had yet.
 *
 * Start MySQL in the XAMPP Control Panel first, then double-click tools\setup.bat, or run this
 * in the project folder:
 *     C:\xampp\php\php.exe tools\install-db.php
 * If your MariaDB root account has a password, add:  --root-password=YOUR_PASSWORD
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$configFile = dirname(__DIR__) . '/app/config.php';
if (!is_file($configFile)) {
    $example = (string) @file_get_contents(dirname(__DIR__) . '/app/config.example.php');
    $replaced = 0;
    $settings = str_replace("'password' => '',", "'password' => '" . bin2hex(random_bytes(16)) . "',", $example, $replaced);
    if ($replaced !== 1 || file_put_contents($configFile, $settings) === false) {
        fwrite(STDERR, "Error: could not create app/config.php. Copy app/config.example.php to app/config.php and set db.password.\n");
        exit(1);
    }
    echo "Created app/config.php with a new database password for this computer.\n";
}

require dirname(__DIR__) . '/app/bootstrap.php';

// The tables every version of the database has: finding them means "already installed". Tables
// added later (such as password_resets) come from schema.sql or a migration, not this list.
const APP_TABLES = ['admin', 'categories', 'products', 'restocks', 'restock_items', 'sales', 'sale_items', 'stock_movements'];

$options = getopt('', ['root-user:', 'root-password:']);
$rootUser = is_string($options['root-user'] ?? null) ? $options['root-user'] : 'root';
$rootPassword = is_string($options['root-password'] ?? null) ? $options['root-password'] : '';

$db = config('db');
foreach (['name', 'user'] as $key) {
    if (preg_match('/^[A-Za-z0-9_]+$/', (string) $db[$key]) !== 1) {
        fail("db.{$key} in app/config.php may only use letters, numbers and underscores.");
    }
}
if ((string) $db['password'] === '') {
    fail('Set db.password in app/config.php first.');
}

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $db['host'], $db['port']),
        $rootUser,
        $rootPassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    fail("Cannot connect to MariaDB as '{$rootUser}': {$e->getMessage()}\n"
        . 'Is MySQL started in the XAMPP Control Panel? If root has a password, add --root-password=...');
}

$name = $db['name'];
$user = $db['user'];
$password = $pdo->quote((string) $db['password']);

$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
foreach (['localhost', '127.0.0.1'] as $host) {
    $pdo->exec("CREATE USER IF NOT EXISTS '{$user}'@'{$host}' IDENTIFIED BY {$password}");
    $pdo->exec("ALTER USER '{$user}'@'{$host}' IDENTIFIED BY {$password}");
    $pdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON `{$name}`.* TO '{$user}'@'{$host}'");
}
echo "Database '{$name}' and user '{$user}' are ready (data access only: SELECT, INSERT, UPDATE, DELETE).\n";

$pdo->exec("USE `{$name}`");
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
    version     VARCHAR(100) NOT NULL,
    applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

$migrations = glob(APP_ROOT . '/database/migrations/*.sql') ?: [];
sort($migrations);
$present = array_values(array_intersect(APP_TABLES, $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)));

if ($present === []) {
    run_sql_file($pdo, APP_ROOT . '/database/schema.sql');
    run_sql_file($pdo, APP_ROOT . '/database/seed.sql');
    // schema.sql is always the full current design, so it already includes every update.
    foreach ($migrations as $file) {
        mark_applied($pdo, basename($file, '.sql'));
    }
    $created = count($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)) - 1; // all but schema_migrations
    echo "Created {$created} tables and the default categories.\n";
} elseif (count($present) === count(APP_TABLES)) {
    $applied = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    if ($applied === []) {
        // Tables but no record of updates: the database was made some other way, e.g. schema.sql
        // imported in phpMyAdmin. Record the updates its tables already have instead of re-running them.
        foreach ($migrations as $file) {
            $version = basename($file, '.sql');
            if (migration_present($pdo, $name, $version)) {
                mark_applied($pdo, $version);
                $applied[] = $version;
            }
        }
        if ($applied !== []) {
            echo 'Recorded ' . count($applied) . " database updates the tables already have (the database was made without this tool).\n";
        }
    }
    $pending = array_values(array_filter(
        $migrations,
        static fn (string $file): bool => !in_array(basename($file, '.sql'), $applied, true)
    ));
    foreach ($pending as $file) {
        run_sql_file($pdo, $file);
        mark_applied($pdo, basename($file, '.sql'));
        echo 'Applied database update ' . basename($file) . "\n";
    }
    echo $pending === [] ? "The database is already up to date.\n" : "The database is now up to date. Your data was kept.\n";
} else {
    fail('Only some tables exist (' . implode(', ', $present) . "), so the database looks half-installed.\n"
        . "If it holds nothing you need, drop the '{$name}' database in phpMyAdmin and run this again.");
}

echo 'Done. Open http://localhost' . url() . " in your browser.\n";

/** Runs an .sql file: whole-line comments are skipped, and each ";" that ends a line ends a statement. */
function run_sql_file(PDO $pdo, string $file): void
{
    $lines = explode("\n", str_replace("\r\n", "\n", (string) file_get_contents($file)));
    $lines = array_filter($lines, static fn (string $line): bool => !str_starts_with(ltrim($line), '--'));
    foreach (preg_split('/;\s*$/m', implode("\n", $lines)) as $statement) {
        if (trim($statement) !== '') {
            $pdo->exec($statement);
        }
    }
}

/**
 * Whether the tables already have what a database update adds: one thing each update creates.
 * A new file in database/migrations needs its entry here too.
 */
function migration_present(PDO $pdo, string $database, string $version): bool
{
    $markers = [
        '0001_product_images_and_purchase_price' => ['products', 'image_path'],
        '0002_stock_in_out_and_directions' => ['restocks', 'purchased_on'],
        '0003_sale_notes_and_unit_cost' => ['sales', 'notes'],
        '0004_theme_and_password_recovery' => ['admin', 'theme'],
        '0005_customers_utang_payments_expenses' => ['sales', 'customer_id'],
        '0006_cigarettes_category' => ['products', 'brand'],
        '0007_returns_and_repacks' => ['stock_movements', 'conversion_id'],
    ];
    if (!isset($markers[$version])) {
        return false;
    }
    [$table, $column] = $markers[$version];
    $found = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name = ?');
    $found->execute([$database, $table, $column]);
    return (int) $found->fetchColumn() === 1;
}

function mark_applied(PDO $pdo, string $version): void
{
    $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$version]);
}

function fail(string $message): never
{
    fwrite(STDERR, "Error: {$message}\n");
    exit(1);
}
