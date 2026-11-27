<?php

declare(strict_types=1);

/*
 * Replaces ALL of this computer's store data with a backup made by tools\backup.bat (an older
 * .sql backup from storage\backups works too). Used to move the store to another computer.
 *
 *   0. Checks the backup first: it must open, hold the store's tables and match its checksum.
 *   1. Makes a safety backup of the data already on this computer (storage\backups\...-before-restore.zip).
 *   2. Empties the database and loads the backup into it.
 *   3. Applies the database updates the backup does not have yet (as tools\install-db.php does).
 *   4. Copies the backup's product photos into uploads\products.
 *   5. Runs the record checks of the Capital report on the restored data and shows the result.
 *
 * Drag the backup file onto tools\restore.bat, or run this in the project folder:
 *     C:\xampp\php\php.exe tools\restore.php "D:\sarisari-backup-20261126-101500.zip"
 * Without a file it lists the backups in storage\backups to choose from.
 * If your MariaDB root account has a password, add:  --root-password=YOUR_PASSWORD
 */

use App\Services\BackupService;
use App\Services\ReportService;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

$rootUser = 'root';
$rootPassword = '';
$path = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--root-user=')) {
        $rootUser = substr($arg, 12);
    } elseif (str_starts_with($arg, '--root-password=')) {
        $rootPassword = substr($arg, 16);
    } elseif ($arg !== '') {
        $path = $arg;
    }
}
$db = config('db');
$name = (string) $db['name'];

function ask(string $question): string
{
    echo $question;
    return trim((string) fgets(STDIN));
}

function stop(string $message, int $code = 1): never
{
    fwrite($code === 0 ? STDOUT : STDERR, $message . "\n");
    exit($code);
}

// ---------- Which backup ----------
if ($path === null) {
    $files = array_merge(glob(BackupService::folder() . '/*.zip') ?: [], glob(BackupService::folder() . '/*.sql') ?: []);
    usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
    if ($files === []) {
        stop("There are no backups in storage\\backups. Drag a backup file onto tools\\restore.bat instead.");
    }
    echo "Backups on this computer (newest first):\n";
    foreach ($files as $i => $file) {
        $kind = preg_match(BackupService::FILE_NAME, basename($file), $m) === 1 ? BackupService::KINDS[($m[3] ?? '') === '' ? 'manual' : $m[3]] : 'Older backup';
        printf("  %d. %s  (%s, %s KB, %s)\n", $i + 1, basename($file), date('M j, Y g:i A', filemtime($file)), number_format(filesize($file) / 1024, 1), $kind);
    }
    $choice = ask("\nType the number of the backup to restore (or just press Enter to cancel): ");
    if (!ctype_digit($choice) || !isset($files[(int) $choice - 1])) {
        stop('Cancelled. Nothing was changed.', 0);
    }
    $path = $files[(int) $choice - 1];
}

try {
    $backup = BackupService::open($path);   // refuses a file that is not a store backup, or is damaged
} catch (Throwable $e) {
    stop($e->getMessage() . "\nNothing was changed.");
}
echo str_contains($backup['info'], 'Checksum:')
    ? "Checked: the backup is complete and undamaged (its checksum matches).\n"
    : "Note: this backup was made by an older version, without a checksum, so it could not be checked for damage.\n";
$cleanup = static function () use ($backup): void {
    if (is_file($backup['sql'])) {
        unlink($backup['sql']);   // the cleaned temporary copy
    }
};

// A backup from a newer version of the system cannot be loaded into older system files.
$known = array_map(static fn (string $f): string => basename($f, '.sql'), glob(APP_ROOT . '/database/migrations/*.sql') ?: []);
$newer = array_diff($backup['versions'], $known);
if ($newer !== []) {
    $cleanup();
    stop('This backup comes from a newer version of the system (' . implode(', ', $newer) . ").\n"
        . 'Get the newest system files first (from GitHub), then restore again. Nothing was changed.');
}

// ---------- Confirm ----------
echo "\nBackup: " . basename($path) . "\n";
echo $backup['info'] !== ''
    ? '  ' . str_replace("\n", "\n  ", $backup['info']) . "\n"
    : '  Made: ' . date('M j, Y g:i A', filemtime($path)) . "\n";

try {
    $root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $db['host'], $db['port']), $rootUser, $rootPassword,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    $cleanup();
    stop("Cannot connect to MariaDB as '{$rootUser}': {$e->getMessage()}\n"
        . 'Is MySQL started in the XAMPP Control Panel? If root has a password, add --root-password=...');
}
$tables = (int) $root->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ' . $root->quote($name))->fetchColumn();
if ($tables > 0) {
    try {
        $now = $root->query("SELECT (SELECT COUNT(*) FROM `{$name}`.products), (SELECT COUNT(*) FROM `{$name}`.sales)")->fetch(PDO::FETCH_NUM);
        echo "\nNow on this computer: {$now[0]} products and {$now[1]} sales. These will be REPLACED by the backup.\n";
    } catch (PDOException) {
        echo "\nThe database on this computer is incomplete. It will be REPLACED by the backup.\n";
    }
}
echo "\nThis replaces ALL the store data on this computer (products, stock, sales, utang, payments,\n"
    . "expenses and the admin account) with the backup.\n";
if (strtoupper(ask('Type YES to continue: ')) !== 'YES') {
    $cleanup();
    stop('Cancelled. Nothing was changed.', 0);
}

// ---------- 1. Safety backup of what is here now ----------
$safety = null;
if ($tables > 0) {
    try {
        $safety = BackupService::make('before-restore');
        echo "\nSafety backup of the current data: " . str_replace('/', DIRECTORY_SEPARATOR, $safety) . "\n";
    } catch (Throwable $e) {
        $cleanup();
        stop('Could not make a safety backup of the current data first: ' . $e->getMessage() . "\nNothing was changed.");
    }
}

// ---------- 2. Load the backup into an empty database ----------
echo "Loading the backup...\n";
try {
    $root->exec("DROP DATABASE IF EXISTS `{$name}`");
    $root->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    // --one-database: MariaDB runs only statements meant for this database, as a second guard
    // behind the USE / CREATE DATABASE lines that open() already removed.
    BackupService::run([BackupService::mysqlTool('mysql'), '--host=' . $db['host'], '--port=' . $db['port'], '--user=' . $rootUser,
        '--default-character-set=utf8mb4', '--one-database', $name], $rootPassword, $backup['sql']);
    $loaded = (int) $root->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = {$root->quote($name)} AND table_name IN ('admin', 'products', 'sales')")->fetchColumn();
    if ($loaded !== 3) {
        throw new RuntimeException("the backup's tables did not arrive in the database '{$name}'.");
    }
} catch (Throwable $e) {
    $cleanup();
    stop('Loading the backup failed: ' . $e->getMessage()
        . ($safety !== null ? "\nThe data that was on this computer is safe in:\n  " . str_replace('/', DIRECTORY_SEPARATOR, $safety)
            . "\nRestore that file the same way to get it back." : ''));
}
$cleanup();

// ---------- 3. Database user and updates (tools/install-db.php) ----------
$command = [PHP_BINARY, APP_ROOT . '/tools/install-db.php', '--root-user=' . $rootUser];
if ($rootPassword !== '') {
    $command[] = '--root-password=' . $rootPassword;
}
$process = proc_open($command, [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, APP_ROOT, null, ['bypass_shell' => true]);
fclose($pipes[0]);
if (!is_resource($process) || proc_close($process) !== 0) {
    stop('The backup was loaded, but updating the database failed (see above). Run tools\\setup.bat to try again.');
}

// ---------- 4. Photos ----------
$added = BackupService::restorePhotos($backup['photos']);

$app = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $name), $db['user'], $db['password']);
[$products, $customers, $sales] = $app->query('SELECT (SELECT COUNT(*) FROM products), (SELECT COUNT(*) FROM customers), (SELECT COUNT(*) FROM sales)')->fetch(PDO::FETCH_NUM);
$username = $app->query('SELECT username FROM admin WHERE id = 1')->fetchColumn();
echo "\nRestored: {$products} products, {$customers} customers, {$sales} sales, " . count($backup['photos']) . " photos ({$added} copied).\n";
echo $username !== false
    ? "Log in as '{$username}' with the password used on the computer the backup came from.\n"
    : "The backup has no admin account yet: open the system in a browser to create one.\n";

// ---------- 5. Record checks on the restored data ----------
try {
    App\Core\Database::disconnect();   // the connection opened for the safety backup saw the old database
    $failed = array_keys(array_filter(ReportService::consistencyChecks(), static fn (bool $passed): bool => !$passed));
    echo $failed === []
        ? "Record checks: all passed.\n"
        : "Record checks that FAILED (see the Capital report in the browser):\n  - " . implode("\n  - ", $failed) . "\n";
} catch (Throwable $e) {
    echo 'The record checks could not run: ' . $e->getMessage() . "\n";
}
