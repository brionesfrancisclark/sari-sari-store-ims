<?php

declare(strict_types=1);

/*
 * Copies ALL the store data from this computer (XAMPP) to the cloud database of the website
 * (docs/CLOUD_DEPLOYMENT.md), then checks that every record arrived unchanged.
 *
 *   1. Checks this computer's database and makes a backup of it first (storage\backups).
 *   2. Connects to the cloud database (always encrypted, its certificate checked) and creates the
 *      tables there if needed.
 *   3. Refuses to copy into a cloud database that already has store data, so nothing is ever
 *      doubled. With --replace it first saves a backup of the cloud data on this computer, asks you
 *      to type REPLACE, and then replaces it.
 *   4. Copies every table with the same record numbers, then the product photos (uploads\products).
 *   5. Checks every table record by record (count and SHA-256 checksum on both sides), every photo,
 *      the single admin account, and runs the Capital report's record checks on the cloud data.
 *      A report is saved in storage\logs (no passwords in it).
 *
 * Double-click tools\cloud-migrate.bat, or run in the project folder:
 *     C:\xampp\php\php.exe tools\cloud-migrate.php
 * Options: --replace (see 3), --check (only compare, copy nothing), --ca=FILE (the certificate
 * authorities file, if it is not found by itself).
 * It asks for the cloud database's host, port, user name and password (from TiDB Cloud's Connect
 * button). They are used for this run only and are not saved.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Schema;
use App\Services\BackupService;
use App\Services\ProductImages;
use App\Services\ReportService;

/**
 * Not copied: logins, the record of database updates and the website's own settings (each database
 * keeps its own). product_images is copied and checked with the photos (copy_photos, comparePhotos).
 */
const SKIP_TABLES = ['sessions', 'schema_migrations', 'app_settings', 'product_images'];

$options = ['replace' => false, 'check' => false, 'ca' => null, 'insecure-local' => false];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--replace' || $arg === '--check' || $arg === '--insecure-local') {
        $options[substr($arg, 2)] = true;
    } elseif (str_starts_with($arg, '--ca=')) {
        $options['ca'] = substr($arg, 5);
    } else {
        stop("Unknown option {$arg}. Use --replace, --check or --ca=FILE.");
    }
}

$report = [];
$say = static function (string $line) use (&$report): void {
    echo $line . "\n";
    $report[] = $line;
};

echo "\nSari-Sari Store: copy the store data to the cloud website\n\n";

// ---------- 1. This computer ----------
try {
    $local = Database::pdo();
    $localName = (string) $local->query('SELECT DATABASE()')->fetchColumn();
} catch (Throwable $e) {
    stop('Cannot reach the database on this computer: ' . $e->getMessage() . "\nStart MySQL in the XAMPP Control Panel, then run this again.");
}
$known = array_map(static fn (string $f): string => basename($f, '.sql'), glob(APP_ROOT . '/database/migrations/*.sql') ?: []);
$localVersions = $local->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
$missing = array_diff($known, $localVersions);
if ($missing !== []) {
    stop("The database on this computer needs its updates first (" . implode(', ', $missing) . ").\n"
        . 'Double-click tools\\setup.bat (it keeps all your data), then run this again.');
}
$localTables = tables($local);
$say('This computer: database ' . $localName . ': ' . summary($local));

if (!$options['check']) {
    echo "Making a backup of this computer's data first...\n";
    try {
        $backup = BackupService::make('manual');
        $say('Backup of this computer\'s data (made before copying): ' . $backup);
    } catch (Throwable $e) {
        stop('The backup of this computer\'s data failed, so nothing was copied: ' . $e->getMessage());
    }
}

// ---------- 2. The cloud database ----------
echo "\nThe cloud database (TiDB Cloud: open your cluster, click Connect, and copy these):\n";
$cloudDb = [
    'host' => ask('  Host (e.g. gateway01.ap-southeast-1.prod.aws.tidbcloud.com): ', 'SARISARI_CLOUD_DB_HOST'),
    'port' => (int) (ask('  Port [4000]: ', 'SARISARI_CLOUD_DB_PORT') ?: '4000'),
    'user' => ask('  User (e.g. 2abcDEF.root): ', 'SARISARI_CLOUD_DB_USER'),
    'password' => ask('  Password (shown as you type; not saved): ', 'SARISARI_CLOUD_DB_PASSWORD'),
    'name' => ask('  Database name [sarisari]: ', 'SARISARI_CLOUD_DB_NAME') ?: 'sarisari',
];
if ($cloudDb['host'] === '' || $cloudDb['user'] === '' || preg_match('/^[A-Za-z0-9_]+$/', $cloudDb['name']) !== 1) {
    stop('Host and user are needed, and the database name may only use letters, numbers and underscores.');
}
$isLocalHost = in_array(strtolower($cloudDb['host']), ['127.0.0.1', 'localhost', '::1'], true);
if ($options['insecure-local'] && $isLocalHost) {
    $cloudDb['ssl_ca'] = '';   // only for the automated tests: a test database on this same computer
} else {
    $cloudDb['ssl_ca'] = find_ca($options['ca']);
}
try {
    $cloud = Database::connect(['name' => 'information_schema'] + $cloudDb);
    $cloud->exec("CREATE DATABASE IF NOT EXISTS `{$cloudDb['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $cloud->exec("USE `{$cloudDb['name']}`");
} catch (Throwable $e) {
    $why = $e->getPrevious() !== null ? $e->getPrevious()->getMessage() : $e->getMessage();
    stop("Cannot connect to the cloud database: {$why}\nCheck the host, port, user and password (TiDB Cloud: Connect), and that this computer is online.");
}
if (sameDatabase($local, $cloud)) {
    stop('The cloud settings point at this computer\'s own database. Nothing was copied.');
}
$say('Cloud database: ' . $cloudDb['name'] . ' on ' . $cloudDb['host'] . ' (' . (string) $cloud->query('SELECT VERSION()')->fetchColumn() . ')'
    . ($cloudDb['ssl_ca'] !== '' ? ', encrypted connection' : ''));
try {
    foreach (Schema::install($cloud, seed: false) as $line) {
        $say('  ' . $line);
    }
} catch (Throwable $e) {
    stop('Could not create the tables in the cloud database: ' . $e->getMessage());
}
$cloudTables = tables($cloud);
$dataTables = array_values(array_filter($localTables, static fn (string $t): bool => !in_array($t, SKIP_TABLES, true)));
foreach ($dataTables as $table) {
    if (!in_array($table, $cloudTables, true)) {
        stop("The cloud database has no table {$table}. Is the website running the same version of the system as this computer?");
    }
}

// ---------- 3. Never doubled ----------
$cloudHasData = false;
foreach ($dataTables as $table) {
    if ((int) $cloud->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn() > 0) {
        $cloudHasData = true;
        break;
    }
}
if ($options['check'] || $cloudHasData) {
    $differences = compare($local, $cloud, $dataTables, $say);
    $photoProblems = comparePhotos($cloud, $say);
    if ($differences === [] && $photoProblems === 0) {
        $say("\nThe cloud database already holds exactly the same data as this computer. Nothing was copied.");
        finish($report, $cloud, $say);
        exit(0);
    }
    if ($options['check']) {
        $say("\nThe cloud data is NOT the same as this computer's (see above). Nothing was changed.");
        save_report($report);
        exit(1);
    }
    if (!$options['replace']) {
        $say("\nThe cloud database already has store data that differs from this computer's: " . summary($cloud));
        $say('Nothing was copied, so nothing is doubled. To REPLACE the cloud data with this computer\'s data, run:');
        $say('    tools\\cloud-migrate.bat --replace');
        save_report($report);
        exit(1);
    }
    echo "\nThe cloud database has: " . summary($cloud) . "\n";
    echo "These will be REPLACED by this computer's data (a backup of them is saved here first).\n";
    if (ask('Type REPLACE to continue: ') !== 'REPLACE') {
        stop('Cancelled. Nothing was changed.', 0);
    }
    try {
        $say('Backup of the cloud data (made before replacing it): ' . backup_cloud($cloud));
    } catch (Throwable $e) {
        stop('Could not back up the cloud data first, so nothing was changed: ' . $e->getMessage());
    }
    $cloud->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (array_merge($dataTables, ['product_images', 'sessions']) as $table) {
        $cloud->exec("DELETE FROM `{$table}`");
    }
    $cloud->exec('SET FOREIGN_KEY_CHECKS = 1');
    $say('Emptied the cloud tables (everyone logged in on the website is logged out).');
}

// ---------- 4. Copy ----------
echo "\nCopying...\n";
$cloud->exec('SET FOREIGN_KEY_CHECKS = 0');
try {
    foreach ($dataTables as $table) {
        $copied = copy_table($local, $cloud, $table);
        $say(sprintf('  %-22s %6d records', $table, $copied));
    }
    [$photos, $photoBytes] = copy_photos($local, $cloud);
    $say(sprintf('  %-22s %6d photos (%s KB) from uploads\\products', 'product photos', $photos, number_format($photoBytes / 1024, 1)));
    keep_record_numbers($local, $cloud, $dataTables, $say);
} catch (Throwable $e) {
    $say('COPYING FAILED: ' . $e->getMessage());
    $say('The cloud data is incomplete. Fix the problem, then run: tools\\cloud-migrate.bat --replace');
    save_report($report);
    exit(1);
} finally {
    $cloud->exec('SET FOREIGN_KEY_CHECKS = 1');
}

// ---------- 5. Check ----------
echo "\nChecking every record...\n";
$differences = compare($local, $cloud, $dataTables, $say);
$photoProblems = comparePhotos($cloud, $say);
if ($differences !== [] || $photoProblems > 0) {
    $say("\nCHECK FAILED for: " . implode(', ', $differences) . ($photoProblems > 0 ? " and {$photoProblems} photos" : '')
        . '. Do not use the website yet: run tools\\cloud-migrate.bat --replace to copy again.');
    save_report($report);
    exit(1);
}
$say("\nEvery table and photo on the cloud database matches this computer exactly.");
finish($report, $cloud, $say);

// =============================================================================================

function stop(string $message, int $code = 1): never
{
    fwrite($code === 0 ? STDOUT : STDERR, $message . "\n");
    exit($code);
}

/** Asks a question; an environment variable of that name answers it instead (for the automated tests). */
function ask(string $question, ?string $env = null): string
{
    if ($env !== null && ($value = getenv($env)) !== false && $value !== '') {
        return trim($value);
    }
    echo $question;
    return trim((string) fgets(STDIN));
}

/** The file of trusted certificate authorities, to check the cloud database's certificate. */
function find_ca(?string $given): string
{
    $candidates = array_filter([
        $given,
        (string) ini_get('openssl.cafile'),
        (string) ini_get('curl.cainfo'),
        dirname(PHP_BINARY) . '/extras/ssl/cacert.pem',
        dirname(PHP_BINARY) . '/../apache/bin/curl-ca-bundle.crt',
        'C:/xampp/apache/bin/curl-ca-bundle.crt',
        'C:/xampp/php/extras/ssl/cacert.pem',
        '/etc/ssl/certs/ca-certificates.crt',
        '/etc/pki/tls/certs/ca-bundle.crt',
        '/etc/ssl/cert.pem',
    ]);
    foreach ($candidates as $file) {
        if (is_file($file) && filesize($file) > 1000) {
            return (string) realpath($file);
        }
    }
    stop("Cannot find the file of trusted certificate authorities needed for the encrypted connection.\n"
        . 'Download cacert.pem from https://curl.se/docs/caextract.html and run again with --ca=C:\\path\\to\\cacert.pem');
}

/** @return list<string> */
function tables(PDO $pdo): array
{
    return $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name")
        ->fetchAll(PDO::FETCH_COLUMN);
}

/** @return list<string> */
function columns(PDO $pdo, string $table): array
{
    $statement = $pdo->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY column_name');
    $statement->execute([$table]);
    return $statement->fetchAll(PDO::FETCH_COLUMN);
}

/** @return list<string> the primary key's columns */
function key_columns(PDO $pdo, string $table): array
{
    $statement = $pdo->prepare("SELECT column_name FROM information_schema.key_column_usage
        WHERE table_schema = DATABASE() AND table_name = ? AND constraint_name = 'PRIMARY' ORDER BY ordinal_position");
    $statement->execute([$table]);
    return $statement->fetchAll(PDO::FETCH_COLUMN);
}

function summary(PDO $pdo): string
{
    $count = static function (string $table) use ($pdo): string {
        try {
            return (string) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        } catch (Throwable) {
            return '?';
        }
    };
    return $count('products') . ' products, ' . $count('customers') . ' customers, ' . $count('sales') . ' sales, '
        . $count('customer_payments') . ' payments, ' . $count('stock_movements') . ' stock movements, ' . $count('admin') . ' admin account';
}

function sameDatabase(PDO $a, PDO $b): bool
{
    $id = static fn (PDO $p): string => (string) $p->query("SELECT CONCAT(@@hostname, ':', @@port, '/', DATABASE())")->fetchColumn();
    try {
        return $id($a) === $id($b);
    } catch (Throwable) {
        return false;
    }
}

/** Copies one table's records with their own record numbers. Returns how many. */
function copy_table(PDO $from, PDO $to, string $table): int
{
    $columns = columns($from, $table);
    $missing = array_diff($columns, columns($to, $table));
    if ($missing !== []) {
        throw new RuntimeException("the cloud table {$table} has no column " . implode(', ', $missing));
    }
    $keys = key_columns($from, $table) ?: $columns;
    $list = '`' . implode('`, `', $columns) . '`';
    $rows = $from->query("SELECT {$list} FROM `{$table}` ORDER BY `" . implode('`, `', $keys) . '`', PDO::FETCH_NUM);
    $copied = 0;
    $batch = [];
    $flush = static function () use (&$batch, $to, $table, $list, $columns): void {
        if ($batch === []) {
            return;
        }
        $row = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $statement = $to->prepare("INSERT INTO `{$table}` ({$list}) VALUES " . implode(', ', array_fill(0, count($batch), $row)));
        $i = 1;
        foreach ($batch as $values) {
            foreach ($values as $value) {
                $statement->bindValue($i++, $value, match (true) {
                    $value === null => PDO::PARAM_NULL,
                    is_int($value) => PDO::PARAM_INT,
                    default => PDO::PARAM_STR,
                });
            }
        }
        $statement->execute();
        $batch = [];
    };
    $to->beginTransaction();
    try {
        foreach ($rows as $values) {
            $batch[] = $values;
            $copied++;
            if (count($batch) === 100) {
                $flush();
            }
        }
        $flush();
        $to->commit();
    } catch (Throwable $e) {
        if ($to->inTransaction()) {
            $to->rollBack();
        }
        throw new RuntimeException("copying {$table} failed: " . $e->getMessage(), 0, $e);
    }
    return $copied;
}

/** The photos in uploads/products that the system made. @return array<string, string> name => full path */
function local_photos(): array
{
    $photos = [];
    foreach (glob(APP_ROOT . '/uploads/products/*') ?: [] as $file) {
        if (is_file($file) && preg_match(ProductImages::NAME, basename($file)) === 1) {
            $photos[basename($file)] = $file;
        }
    }
    ksort($photos);
    return $photos;
}

/**
 * Copies the photos into the cloud's product_images table: those kept in this computer's
 * product_images table (a backup restored from the website), then the files in uploads/products.
 * @return array{int, int}
 */
function copy_photos(PDO $local, PDO $cloud): array
{
    $count = 0;
    $bytes = 0;
    if (in_array('product_images', tables($local), true)) {
        $count = copy_table($local, $cloud, 'product_images');
        $bytes = (int) $local->query('SELECT COALESCE(SUM(size), 0) FROM product_images')->fetchColumn();
    }
    foreach (local_photos() as $name => $file) {
        $data = (string) file_get_contents($file);
        ProductImages::saveToDatabase($name, (string) ProductImages::contentType($name), $data, $cloud);
        $count++;
        $bytes += strlen($data);
    }
    return [$count, $bytes];
}

/** The next record numbers on the cloud match this computer's (numbers of deleted records are not reused). */
function keep_record_numbers(PDO $local, PDO $cloud, array $tables, callable $say): void
{
    foreach ($tables as $table) {
        $next = $local->query("SHOW TABLE STATUS LIKE " . $local->quote($table))->fetch()['Auto_increment'] ?? null;
        if ($next === null) {
            continue;
        }
        try {
            $cloud->exec("ALTER TABLE `{$table}` AUTO_INCREMENT = " . (int) $next);
        } catch (Throwable $e) {
            $say("  Note: the next record number of {$table} could not be set to {$next} ({$e->getMessage()}); new records still get new numbers.");
        }
    }
}

/**
 * Compares every table record by record: count, and a SHA-256 checksum of all values in order of the
 * primary key. @return list<string> the tables that differ
 */
function compare(PDO $local, PDO $cloud, array $tables, callable $say): array
{
    $differ = [];
    foreach ($tables as $table) {
        [$localCount, $localSum] = checksum($local, $table);
        [$cloudCount, $cloudSum] = checksum($cloud, $table, columns($local, $table));
        $same = $localCount === $cloudCount && hash_equals($localSum, $cloudSum);
        $say(sprintf('  %-22s this computer %6d, cloud %6d, checksum %s  %s', $table, $localCount, $cloudCount, substr($localSum, 0, 12),
            $same ? 'MATCH' : 'DIFFERENT'));
        if (!$same) {
            $differ[] = $table;
        }
    }
    return $differ;
}

/** @return array{int, string} record count and checksum */
function checksum(PDO $pdo, string $table, ?array $columns = null): array
{
    $columns ??= columns($pdo, $table);
    $keys = key_columns($pdo, $table) ?: $columns;
    $hash = hash_init('sha256');
    $count = 0;
    $rows = $pdo->query('SELECT `' . implode('`, `', $columns) . "` FROM `{$table}` ORDER BY `" . implode('`, `', $keys) . '`', PDO::FETCH_NUM);
    foreach ($rows as $row) {
        foreach ($row as $value) {
            hash_update($hash, $value === null ? 'N;' : 'S' . strlen((string) $value) . ':' . $value . ';');
        }
        hash_update($hash, "\n");
        $count++;
    }
    return [$count, hash_final($hash)];
}

/** Every photo of uploads/products is in the cloud with the same content. Returns how many are not. */
function comparePhotos(PDO $cloud, callable $say): int
{
    $problems = 0;
    $photos = local_photos();
    // name => [sha256, size] of every photo on this computer: files, and the product_images table.
    $expected = [];
    foreach ($photos as $name => $file) {
        $expected[$name] = [(string) hash_file('sha256', $file), (int) filesize($file)];
    }
    $local = Database::pdo();
    if (in_array('product_images', tables($local), true)) {
        foreach ($local->query('SELECT name, data FROM product_images') as $row) {
            $expected[$row['name']] ??= [hash('sha256', (string) $row['data']), strlen((string) $row['data'])];
        }
    }
    $statement = $cloud->prepare('SELECT data FROM product_images WHERE name = ?');
    foreach ($expected as $name => [$sha, $size]) {
        $statement->execute([$name]);
        $data = $statement->fetchColumn();
        // The photo itself is read back and hashed, not just the checksum stored next to it.
        if ($data === false || strlen((string) $data) !== $size || !hash_equals($sha, hash('sha256', (string) $data))) {
            $problems++;
        }
    }
    $cloudCount = (int) $cloud->query('SELECT COUNT(*) FROM product_images')->fetchColumn();
    if ($cloudCount !== count($expected)) {
        $problems += abs($cloudCount - count($expected));
    }
    $say(sprintf('  %-22s this computer %6d, cloud %6d, %s', 'product photos', count($expected), $cloudCount,
        $problems === 0 ? 'all MATCH (each photo read back)' : "{$problems} DIFFERENT or missing"));
    // Products whose photo file is not on this computer (it was deleted by hand): shown, not fatal.
    $paths = $cloud->query("SELECT image_path FROM products WHERE image_path IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    $lost = array_filter($paths, static fn (string $p): bool => !isset($expected[basename($p)])
        && (int) $cloud->query('SELECT COUNT(*) FROM product_images WHERE name = ' . $cloud->quote(basename($p)))->fetchColumn() === 0);
    if ($lost !== []) {
        $say('  Note: ' . count($lost) . ' products point to a photo that is not in uploads\\products on this computer either (they show the "no image" picture).');
    }
    return $problems;
}

/** Saves a backup of the cloud data in storage/backups before it is replaced. Returns the file. */
function backup_cloud(PDO $cloud): string
{
    $folder = BackupService::folder();
    $zipPath = $folder . '/sarisari-backup-' . date('Ymd-His') . '-before-restore.zip';
    $sql = $folder . '/.cloud-' . bin2hex(random_bytes(6)) . '.sql';
    try {
        BackupService::dumpWithPhp($sql, $cloud);
        $checksum = hash_file('sha256', $sql);
        $zip = new PharData($zipPath, 0, null, Phar::ZIP);
        $zip->addFile($sql, 'database.sql');
        $zip->addFromString('backup-info.txt', "Sari-Sari Store backup\nMade:      " . date('Y-m-d H:i') . "\n"
            . "From:      the cloud database, before tools/cloud-migrate.php replaced it\n" . 'Contents:  ' . summary($cloud) . "\n"
            . "Checksum:  sha256 {$checksum}\n");
        unset($zip);
    } finally {
        if (is_file($sql)) {
            unlink($sql);
        }
    }
    BackupService::verify($zipPath);
    return $zipPath;
}

/** The single admin account, the record checks of the Capital report on the cloud data, and the report file. */
function finish(array &$report, PDO $cloud, callable $say): void
{
    $admins = $cloud->query('SELECT id, username FROM admin')->fetchAll();
    $say(count($admins) === 1
        ? "Admin account: exactly one ('{$admins[0]['username']}'), with the same password as on this computer."
        : 'WARNING: the cloud database has ' . count($admins) . ' admin accounts (expected exactly 1).');
    try {
        Database::setConnection($cloud);
        $failed = array_keys(array_filter(ReportService::consistencyChecks(), static fn (bool $passed): bool => !$passed));
        $say($failed === [] ? 'Record checks (Capital report) on the cloud data: all passed.'
            : "Record checks that FAILED on the cloud data:\n  - " . implode("\n  - ", $failed));
    } catch (Throwable $e) {
        $say('The record checks could not run on the cloud data: ' . $e->getMessage());
    } finally {
        Database::setConnection(null);
    }
    save_report($report);
    echo "\nDone. Open the website and log in with the same username and password as on this computer.\n";
}

function save_report(array $report): void
{
    $file = APP_ROOT . '/storage/logs/cloud-migration-' . date('Ymd-His') . '.txt';
    file_put_contents($file, "Sari-Sari Store: copy to the cloud database, " . date('Y-m-d H:i:s') . "\n\n" . implode("\n", $report) . "\n");
    echo "\nReport saved: {$file}\n";
}
