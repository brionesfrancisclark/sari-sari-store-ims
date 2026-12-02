<?php

declare(strict_types=1);

/*
 * Brings a store backup (a zip made by the Backups page or tools\backup.bat) into the cloud website,
 * through the website's one-time import (cloud-import.php), then checks every record.
 * This is the way used when the store computer cannot reach the cloud database directly; with XAMPP
 * on the store computer, tools\cloud-migrate.bat does the same in one step.
 *
 *   php tools/cloud-import-client.php BACKUP.zip --url=https://your-site.onrender.com/ [--reset]
 *
 * The import token is read from the environment variable SARISARI_IMPORT_TOKEN (the same value the
 * website has). Needs a MariaDB/MySQL on this computer where root may create a scratch database
 * (sarisari_import): the backup is loaded there first, checked, brought up to date and then sent.
 *
 *   1. Checks the backup (it must open, hold the store's tables and match its checksum).
 *   2. Loads it into the scratch database and applies the database updates it does not have yet.
 *   3. Refuses if the website already has store data (nothing is ever doubled); --reset empties it first.
 *   4. Sends every table with its own record numbers, and the photos.
 *   5. Compares every table's record count and SHA-256 checksum on both sides, checks the single admin
 *      account and the Capital report's record checks on the website.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Schema;
use App\Services\BackupService;
use App\Services\DataTransfer;
use App\Services\ProductImages;

$path = null;
$url = '';
$reset = false;
$scratch = 'sarisari_import';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--url=')) {
        $url = rtrim(substr($arg, 6), '/') . '/';
    } elseif ($arg === '--reset') {
        $reset = true;
    } elseif (str_starts_with($arg, '--scratch-db=')) {
        $scratch = substr($arg, 13);
    } else {
        $path = $arg;
    }
}
$token = (string) getenv('SARISARI_IMPORT_TOKEN');
if ($path === null || !str_starts_with($url, 'https://') && !str_starts_with($url, 'http://127.0.0.1') || strlen($token) < 32
    || preg_match('/^[A-Za-z0-9_]+$/', $scratch) !== 1) {
    fwrite(STDERR, "Use: SARISARI_IMPORT_TOKEN=... php tools/cloud-import-client.php BACKUP.zip --url=https://site/ [--reset]\n");
    exit(1);
}

$call = static function (array $body) use ($url, $token): array {
    for ($try = 1; ; $try++) {
        $curl = curl_init($url . 'cloud-import.php');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Import-Token: ' . $token],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_CAINFO => (string) (getenv('SSL_CERT_FILE') ?: '/etc/ssl/certs/ca-certificates.crt'),
        ]);
        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        $data = is_string($response) ? json_decode($response, true) : null;
        if ($status === 200 && is_array($data)) {
            return $data;
        }
        // The free website may be waking up (it sleeps after 15 idle minutes): try again a few times.
        if ($try < 6 && ($status === 0 || $status >= 502)) {
            sleep(15);
            continue;
        }
        throw new RuntimeException("The website answered {$status}: " . ($data['error'] ?? ($error !== '' ? $error : substr((string) $response, 0, 300))));
    }
};

// ---------- 1 and 2. The backup, in a scratch database ----------
$backup = BackupService::open($path);
echo str_contains($backup['info'], 'Checksum:') ? "Backup checked: complete and undamaged (checksum matches).\n"
    : "Note: this backup has no checksum (made by an older version), so it could not be checked for damage.\n";
echo $backup['info'] !== '' ? '  ' . str_replace("\n", "\n  ", $backup['info']) . "\n" : '';
$db = config('db');
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $db['host'], $db['port']), 'root', (string) getenv('SARISARI_ROOT_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec("DROP DATABASE IF EXISTS `{$scratch}`");
$root->exec("CREATE DATABASE `{$scratch}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
BackupService::run([BackupService::mysqlTool('mysql'), '--host=' . $db['host'], '--port=' . $db['port'], '--user=root',
    '--default-character-set=utf8mb4', '--one-database', $scratch], (string) getenv('SARISARI_ROOT_PASSWORD'), $backup['sql']);
unlink($backup['sql']);
$local = Database::connect(['name' => $scratch, 'user' => 'root', 'password' => (string) getenv('SARISARI_ROOT_PASSWORD')] + $db);
foreach (Schema::install($local, seed: false) as $line) {
    echo "  {$line}\n";
}
$photos = 0;
foreach ($backup['photos'] as $name => $file) {
    ProductImages::saveToDatabase((string) $name, (string) ProductImages::contentType((string) $name), (string) file_get_contents($file), $local);
    $photos++;
}
$tables = array_merge(DataTransfer::dataTables($local), ['product_images']);
echo "Loaded the backup: " . implode(', ', array_map(static fn (string $t): string => $t . ' ' . $local->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn(), $tables)) . "\n";

// ---------- 3. Never doubled ----------
$status = $call(['action' => 'status']);
$hasData = array_sum(array_intersect_key($status['tables'], array_flip($tables))) > 0;
echo 'Website database: ' . ($status['tidb'] ? 'TiDB' : 'MySQL') . ", version {$status['version']}, "
    . ($hasData ? 'already has records' : 'empty') . "\n";
if ($hasData && !$reset) {
    fwrite(STDERR, "The website already has store data: nothing was sent, so nothing is doubled. Use --reset to replace it.\n");
    exit(1);
}
if ($hasData) {
    $call(['action' => 'reset']);
    echo "Emptied the website's tables (--reset).\n";
}

// ---------- 4. Send ----------
foreach ($tables as $table) {
    $columns = DataTransfer::columns($local, $table);
    $binary = DataTransfer::binaryColumns($local, $table);
    $binaryAt = array_keys(array_filter($columns, static fn (string $c): bool => in_array($c, $binary, true)));
    $batch = [];
    $bytes = 0;
    $sent = 0;
    $first = true;
    $flush = static function () use (&$batch, &$bytes, &$sent, &$first, $call, $table, $columns, $binary): void {
        if ($batch === []) {
            return;
        }
        $sent += (int) $call(['action' => 'rows', 'table' => $table, 'columns' => $columns, 'binary' => $binary, 'rows' => $batch, 'first' => $first])['added'];
        $first = false;
        $batch = [];
        $bytes = 0;
    };
    foreach (DataTransfer::rows($local, $table, $columns) as $row) {
        foreach ($binaryAt as $i) {
            if ($row[$i] !== null) {
                $row[$i] = base64_encode((string) $row[$i]);
            }
        }
        $batch[] = $row;
        $bytes += strlen(json_encode($row));
        if (count($batch) >= 300 || $bytes > 4_000_000) {
            $flush();
        }
    }
    $flush();
    printf("  sent %-22s %6d records\n", $table, $sent);
}
$problems = $call(['action' => 'next', 'next' => DataTransfer::nextNumbers($local, DataTransfer::dataTables($local))])['problems'];
foreach ($problems as $problem) {
    echo "  Note: next record number not set for {$problem}\n";
}

// ---------- 5. Check ----------
$columns = [];
foreach ($tables as $table) {
    $columns[$table] = DataTransfer::columns($local, $table);
}
$remote = $call(['action' => 'verify', 'columns' => $columns]);
$bad = [];
echo "\nChecking every record:\n";
foreach ($tables as $table) {
    [$count, $sum] = DataTransfer::checksum($local, $table, $columns[$table]);
    $same = isset($remote['tables'][$table]) && $remote['tables'][$table]['count'] === $count && hash_equals($sum, (string) $remote['tables'][$table]['checksum']);
    printf("  %-22s backup %6d, website %6d, checksum %s  %s\n", $table, $count, $remote['tables'][$table]['count'] ?? -1, substr($sum, 0, 12), $same ? 'MATCH' : 'DIFFERENT');
    if (!$same) {
        $bad[] = $table;
    }
}
echo $remote['admins'] === 1 ? "Admin account: exactly one, with the same username and password as in the backup.\n"
    : "WARNING: the website has {$remote['admins']} admin accounts (expected 1).\n";
echo $remote['failed_checks'] === [] ? "Record checks (Capital report) on the website: all passed.\n"
    : "Record checks that FAILED on the website: " . implode('; ', $remote['failed_checks']) . "\n";
$root->exec("DROP DATABASE IF EXISTS `{$scratch}`");
if ($bad !== [] || $remote['admins'] !== 1) {
    fwrite(STDERR, "\nCHECK FAILED for: " . implode(', ', $bad) . ". Run again with --reset.\n");
    exit(1);
}
echo "\nEvery table and photo on the website matches the backup exactly.\n";
