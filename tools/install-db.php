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
try {
    foreach (App\Core\Schema::install($pdo) as $line) {
        echo $line . "\n";
    }
} catch (RuntimeException $e) {
    fail($e->getMessage());
}

echo 'Done. Open http://localhost' . url() . " in your browser.\n";

function fail(string $message): never
{
    fwrite(STDERR, "Error: {$message}\n");
    exit(1);
}
