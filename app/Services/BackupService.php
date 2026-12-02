<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use PDO;
use Phar;
use PharData;
use RuntimeException;

/**
 * Backups: to keep the store's data safe, and to move it to another computer.
 * A backup is one zip file in storage/backups, named sarisari-backup-YYYYMMDD-HHMMSS-<kind>.zip:
 *   database.sql      every table and record (made by MariaDB's mysqldump)
 *   photos/...        the uploaded product photos (uploads/products)
 *   backup-info.txt   when it was made, what is in it, and the SHA-256 checksum of database.sql
 * Zip files are written with PHP's built-in Phar, so no extra PHP extension is needed.
 *
 * Kinds: auto (the daily backup: Windows Task Scheduler, or the first time the system is opened
 * on a day without one), manual (tools/backup.bat or "Make a backup now") and before-restore (the
 * safety copy restore.php makes). Only the newest backup.keep_auto automatic copies are kept; the
 * others are never deleted by the system. Every new backup is checked by reading it back, and can
 * also be copied to a second folder (backup.copy_to: a USB drive or a Google Drive folder).
 * The outcome of the last attempt is kept in storage/backups/backup-status.json for the warnings.
 */
final class BackupService
{
    public const FOLDER = 'storage/backups';
    public const PHOTO_NAME = '/^[0-9a-f]{32}\.(jpg|png|gif|webp)$/';
    /** A backup file's name; groups: date, time, kind (none for backups made before kinds existed). */
    public const FILE_NAME = '/^sarisari-backup-(\d{8})-(\d{6})(?:-(auto|manual|before-restore))?\.zip$/';
    public const KINDS = ['auto' => 'Automatic', 'manual' => 'Made by hand', 'before-restore' => 'Safety copy before a restore'];
    private const PHOTO_FOLDER = 'uploads/products';
    private const STATUS_FILE = 'backup-status.json';

    /**
     * Makes a backup of the given kind, checks it by reading it back, copies it to backup.copy_to
     * if set, removes automatic copies beyond backup.keep_auto, and records the outcome (also when
     * it fails). Returns the zip file's full path.
     */
    public static function make(string $kind): string
    {
        if (!isset(self::KINDS[$kind])) {
            throw new RuntimeException("Unknown backup kind: {$kind}");
        }
        $folder = self::folder();
        $lock = fopen($folder . '/.backup.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another backup is being made right now. Wait a minute, then try again.');
        }
        $path = null;
        try {
            $path = self::create('-' . $kind);
            self::verify($path);
            $status = self::readStatus();
            $status['last_success'] = ['at' => date('Y-m-d H:i:s'), 'file' => basename($path), 'kind' => $kind, 'size' => (int) filesize($path)];
            $status['copy_error'] = self::copyElsewhere($path);
            self::prune($folder);
            self::writeStatus($status);
            return $path;
        } catch (\Throwable $e) {
            // A zip that failed its check is not a backup: it is removed so it is never mistaken for one.
            if ($path !== null && is_file($path)) {
                @unlink($path);
            }
            $status = self::readStatus();
            $status['last_failure'] = ['at' => date('Y-m-d H:i:s'), 'kind' => $kind, 'message' => mb_substr($e->getMessage(), 0, 500)];
            self::writeStatus($status);
            throw $e;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Makes a backup of this computer's data and returns the zip file's full path. Use make(), which also checks and records it. */
    public static function create(string $nameSuffix = ''): string
    {
        $db = config('db');
        $folder = self::folder();
        $zipPath = $folder . '/sarisari-backup-' . date('Ymd-His') . $nameSuffix . '.zip';
        // Names are to the second: a second backup in the same second waits for the next one
        // (PharData would otherwise add to the existing zip).
        for ($try = 0; is_file($zipPath) && $try < 3; $try++) {
            sleep(1);
            $zipPath = $folder . '/sarisari-backup-' . date('Ymd-His') . $nameSuffix . '.zip';
        }
        if (is_file($zipPath)) {
            throw new RuntimeException('A backup with the same name already exists. Try again in a moment.');
        }
        $sqlFile = $folder . '/.backup-' . bin2hex(random_bytes(6)) . '.sql';

        try {
            if (self::usePhpEngine()) {
                self::dumpWithPhp($sqlFile);
            } else {
                self::run([self::mysqlTool('mysqldump'), '--host=' . $db['host'], '--port=' . $db['port'], '--user=' . $db['user'],
                    '--single-transaction', '--skip-triggers', '--default-character-set=utf8mb4', '--result-file=' . $sqlFile, $db['name']],
                    (string) $db['password']);
            }
            // A complete dump ends with this line; without it the dump was cut short.
            if (!str_contains(self::tail($sqlFile), '-- Dump completed')) {
                throw new RuntimeException('The database dump is incomplete (it stopped early).');
            }
            $checksum = hash_file('sha256', $sqlFile);

            $photos = array_values(array_filter(
                glob(APP_ROOT . '/' . self::PHOTO_FOLDER . '/*') ?: [],
                static fn (string $file): bool => is_file($file) && preg_match(self::PHOTO_NAME, basename($file)) === 1
            ));
            $zip = new PharData($zipPath, 0, null, Phar::ZIP);
            $zip->addFile($sqlFile, 'database.sql');
            foreach ($photos as $photo) {
                $zip->addFile($photo, 'photos/' . basename($photo));
            }
            $photoCount = count($photos);
            if (ProductImages::inDatabase()) {
                $photoCount = (int) Database::value('SELECT COUNT(*) FROM product_images');   // inside database.sql
            }
            $zip->addFromString('backup-info.txt', self::info($photoCount) . "Checksum:  sha256 {$checksum}\n");
            unset($zip);   // writes the file
        } finally {
            if (is_file($sqlFile)) {
                unlink($sqlFile);
            }
        }
        return $zipPath;
    }

    /**
     * Reads a backup: a zip made by create(), or a plain .sql file from mysqldump.
     * Returns sql (a cleaned temporary copy of the SQL: delete it after use), photos (name => path
     * inside the zip), info (text), versions (database updates it has) and removed (lines taken out).
     *
     * The copy never contains USE or CREATE DATABASE lines: a dump made with --databases switches to
     * the database it came from, and loading it must never reach any database but this computer's own.
     */
    public static function open(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException("File not found: {$path}");
        }
        $photos = [];
        $info = '';
        $source = $path;
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'zip') {
            $sqlInZip = null;
            foreach (new \RecursiveIteratorIterator(new PharData($path)) as $entry) {
                $inside = str_replace('\\', '/', $entry->getPathname());
                $inside = substr($inside, (int) strripos($inside, '.zip/') + 5);   // the path inside the zip
                if ($inside === 'database.sql') {
                    $sqlInZip = $entry->getPathname();
                } elseif ($inside === 'backup-info.txt') {
                    $info = (string) file_get_contents($entry->getPathname());
                } elseif (preg_match('#^photos/([^/]+)$#', $inside, $m) === 1 && preg_match(self::PHOTO_NAME, $m[1]) === 1) {
                    $photos[$m[1]] = $entry->getPathname();
                }
            }
            if ($sqlInZip === null) {
                throw new RuntimeException('This zip file is not a store backup (it has no database.sql).');
            }
            // Backups that carry a checksum are checked: a damaged or changed file is never loaded.
            if (preg_match('/^Checksum:\s+sha256 ([0-9a-f]{64})$/m', $info, $m) === 1 && !hash_equals($m[1], (string) hash_file('sha256', $sqlInZip))) {
                throw new RuntimeException('This backup is damaged: its database.sql does not match the checksum saved with it. Use another backup.');
            }
            $source = $sqlInZip;
        }

        $sql = self::folder() . '/.restore-' . bin2hex(random_bytes(6)) . '.sql';
        $in = fopen($source, 'rb');
        $out = fopen($sql, 'wb');
        $removed = 0;
        $tables = [];
        $versions = [];
        $inVersions = false;   // inside the INSERT INTO `schema_migrations` statement (one row per line)
        while (($line = fgets($in)) !== false) {
            if (preg_match('/^\s*(USE\s|CREATE\s+DATABASE\b)/i', $line) === 1) {
                $removed++;
                continue;
            }
            fwrite($out, $line);
            if (preg_match('/^CREATE TABLE `([a-z_]+)`/', $line, $m) === 1) {
                $tables[] = $m[1];
            }
            if (str_starts_with($line, 'INSERT INTO `schema_migrations`')) {
                $inVersions = true;
            }
            if ($inVersions) {
                preg_match_all("/\('(\d{4}_[A-Za-z0-9_]+)'/", $line, $found);
                array_push($versions, ...$found[1]);
                $inVersions = !str_ends_with(rtrim($line), ';');
            }
        }
        fclose($in);
        fclose($out);

        if (!in_array('admin', $tables, true) || !in_array('products', $tables, true)) {
            unlink($sql);
            throw new RuntimeException('This file is not a backup of the store database.');
        }
        sort($versions);
        return ['sql' => $sql, 'photos' => $photos, 'info' => trim($info), 'versions' => $versions, 'removed' => $removed];
    }

    /** Copies a backup's photos into uploads/products (existing files are kept). Returns how many were added. */
    public static function restorePhotos(array $photos): int
    {
        $folder = APP_ROOT . '/' . self::PHOTO_FOLDER;
        if (!is_dir($folder)) {
            mkdir($folder, 0775, true);
        }
        $added = 0;
        foreach ($photos as $name => $source) {
            if (preg_match(self::PHOTO_NAME, (string) $name) === 1 && !is_file("{$folder}/{$name}")) {
                copy($source, "{$folder}/{$name}");
                $added++;
            }
        }
        return $added;
    }

    /**
     * Full path of a MariaDB program (mysql, mysqldump): backup.mysql_bin in app/config.php if set,
     * else XAMPP's mysql\\bin (next to php.exe from the command line, or two folders above this
     * project when it runs in Apache), else the usual places on Linux.
     */
    public static function mysqlTool(string $name): string
    {
        $candidates = [];
        $configured = rtrim((string) config('backup.mysql_bin', ''), '/\\');
        if ($configured !== '') {
            array_push($candidates, "{$configured}/{$name}.exe", "{$configured}/{$name}");
        }
        array_push(
            $candidates,
            dirname(PHP_BINARY) . "/../mysql/bin/{$name}.exe",
            dirname(APP_ROOT, 2) . "/mysql/bin/{$name}.exe",
            "C:/xampp/mysql/bin/{$name}.exe",
        );
        if (DIRECTORY_SEPARATOR === '/') {
            array_push($candidates, "/usr/bin/{$name}", "/usr/local/bin/{$name}", "/opt/lampp/bin/{$name}");
        }
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return (string) realpath($candidate);
            }
        }
        throw new RuntimeException("Cannot find {$name}.exe of XAMPP's MySQL (looked in the mysql\\bin folder of XAMPP). "
            . 'Set backup.mysql_bin in app/config.php to that folder.');
    }

    /**
     * Reads a backup back and checks it: the zip opens, it has database.sql with the store's tables,
     * and database.sql matches the checksum in backup-info.txt. Throws when it does not.
     */
    public static function verify(string $path): void
    {
        $backup = self::open($path);   // checks the zip, the tables and the checksum
        unlink($backup['sql']);
        if (!str_contains($backup['info'], 'Checksum:')) {
            throw new RuntimeException('The backup was written without its checksum.');
        }
    }

    /**
     * The backups in storage/backups, newest first.
     *
     * @return list<array{name: string, path: string, kind: string, made_at: string, size: int}>
     */
    public static function list(): array
    {
        $backups = [];
        foreach (glob(self::folder() . '/sarisari-backup-*.zip') ?: [] as $path) {
            if (preg_match(self::FILE_NAME, basename($path), $m) !== 1) {
                continue;
            }
            $madeAt = \DateTimeImmutable::createFromFormat('Ymd His', $m[1] . ' ' . $m[2]);
            $backups[] = [
                'name' => basename($path),
                'path' => $path,
                'kind' => ($m[3] ?? '') === '' ? 'manual' : $m[3],
                'made_at' => $madeAt === false ? date('Y-m-d H:i:s', (int) filemtime($path)) : $madeAt->format('Y-m-d H:i:s'),
                'size' => (int) filesize($path),
            ];
        }
        usort($backups, static fn (array $a, array $b): int => [$b['made_at'], $b['name']] <=> [$a['made_at'], $a['name']]);
        return $backups;
    }

    /** A backup in storage/backups by its file name, or null (only names the system makes are accepted). */
    public static function find(string $name): ?array
    {
        if (preg_match(self::FILE_NAME, $name) !== 1) {
            return null;
        }
        foreach (self::list() as $backup) {
            if ($backup['name'] === $name) {
                return $backup;
            }
        }
        return null;
    }

    /**
     * The outcome of the last backups: last_success {at, file, kind, size}, last_failure {at, kind,
     * message} and copy_error (a problem copying to backup.copy_to). Each may be missing. Until this
     * version made its first backup (no status recorded yet), the newest backup in the folder counts
     * as the last success, so backups made by older versions are not reported as missing.
     */
    public static function status(): array
    {
        if (config('backup.status_in_database', false) || is_file(self::folder() . '/' . self::STATUS_FILE)) {
            return self::readStatus();
        }
        $newest = self::list()[0] ?? null;
        return $newest === null ? [] : ['last_success' => ['at' => $newest['made_at'], 'file' => $newest['name'], 'kind' => $newest['kind'], 'size' => $newest['size']]];
    }

    /**
     * Is the data safely backed up? level: ok, warning (the last backup is older than
     * backup.warn_after_hours, 26 by default) or danger (none yet, the last attempt failed, or older
     * than backup.danger_after_hours, 72 by default), with a message for the owner.
     *
     * @return array{level: string, message: string, last: ?array, hours: ?float, failure: ?array}
     */
    public static function health(): array
    {
        // Shown on every page: a backup folder that cannot be used is reported here, never an error page.
        try {
            $status = self::status();
        } catch (\Throwable $e) {
            error_log('Backup status could not be read: ' . $e->getMessage());
            return ['level' => 'danger', 'message' => 'Backups cannot be saved: ' . $e->getMessage(), 'last' => null, 'hours' => null, 'failure' => null];
        }
        $last = $status['last_success'] ?? null;
        $failure = $status['last_failure'] ?? null;
        $hours = $last === null ? null : (time() - strtotime($last['at'])) / 3600;
        $warnAfter = (float) config('backup.warn_after_hours', 26);
        $dangerAfter = (float) config('backup.danger_after_hours', 72);
        $failedSince = $failure !== null && ($last === null || $failure['at'] > $last['at']);
        [$level, $message] = match (true) {
            $failedSince => ['danger', 'The last backup failed (' . format_datetime($failure['at']) . '): ' . $failure['message']],
            $last === null => ['danger', 'No backup of the store data has been made yet.'],
            $hours > $dangerAfter => ['danger', 'The last backup is ' . self::age($hours) . ' old.'],
            $hours > $warnAfter => ['warning', 'The last backup is ' . self::age($hours) . ' old.'],
            default => ['ok', 'Last backup ' . self::age($hours) . ' ago.'],
        };
        return ['level' => $level, 'message' => $message, 'last' => $last, 'hours' => $hours, 'failure' => $failedSince ? $failure : null];
    }

    /**
     * The automatic backup when the system is opened (backup.auto_on_open, on by default): makes one
     * if the last is more than a day old and no attempt failed in the last hour. Returns the new
     * backup's path, or null when none was due or it failed (the failure is recorded for the warning).
     */
    public static function autoBackupIfDue(): ?string
    {
        if (!config('backup.auto_on_open', true)) {
            return null;
        }
        // Never stops the dashboard: any problem is logged and shown by health() instead.
        try {
            $status = self::status();
            $lastAt = $status['last_success']['at'] ?? null;
            $failedAt = $status['last_failure']['at'] ?? null;
            $due = $lastAt === null || strtotime($lastAt) < time() - 24 * 3600;
            $recentFailure = $failedAt !== null && strtotime($failedAt) > time() - 3600;
            if (!$due || $recentFailure) {
                return null;
            }
            return self::make('auto');
        } catch (\Throwable $e) {
            error_log('Automatic backup failed: ' . $e->getMessage());
            return null;
        }
    }

    /** "3 hours", "2 days". */
    public static function age(float $hours): string
    {
        return match (true) {
            $hours < 1 => 'less than an hour',
            $hours < 48 => plural((int) floor($hours), 'hour'),
            default => plural((int) floor($hours / 24), 'day'),
        };
    }

    /** Keeps only the newest backup.keep_auto automatic backups in $folder (14 by default); other kinds are kept. */
    public static function prune(string $folder): int
    {
        $keep = max(1, (int) config('backup.keep_auto', 14));
        $auto = [];
        foreach (glob($folder . '/sarisari-backup-*-auto.zip') ?: [] as $path) {
            if (preg_match(self::FILE_NAME, basename($path)) === 1) {
                $auto[] = $path;
            }
        }
        rsort($auto);   // the names start with the date and time, so this is newest first
        $removed = 0;
        foreach (array_slice($auto, $keep) as $old) {
            if (@unlink($old)) {
                $removed++;
            }
        }
        return $removed;
    }

    /** Copies a new backup to backup.copy_to, if set, and keeps that folder tidy too. Returns a problem, or null. */
    private static function copyElsewhere(string $path): ?string
    {
        $target = rtrim((string) config('backup.copy_to', ''), '/\\');
        if ($target === '') {
            return null;
        }
        if (!is_dir($target) || !is_writable($target)) {
            return "The second copy could not be saved: the folder {$target} is not there or cannot be written (is the USB drive plugged in?).";
        }
        if (!@copy($path, $target . '/' . basename($path)) || filesize($target . '/' . basename($path)) !== filesize($path)) {
            return "The second copy could not be saved in {$target}.";
        }
        self::prune($target);
        return null;
    }

    /**
     * The folder the backups are kept in: storage/backups. The automated tests set
     * SARISARI_BACKUP_DIR to use a folder of their own, so they never touch real backups.
     */
    public static function folder(): string
    {
        $folder = (string) (getenv('SARISARI_BACKUP_DIR') ?: APP_ROOT . '/' . self::FOLDER);
        if (!is_dir($folder) && !@mkdir($folder, 0775, true) && !is_dir($folder)) {
            throw new RuntimeException("the backup folder {$folder} does not exist and cannot be created (check its permissions).");
        }
        return $folder;
    }

    private static function readStatus(): array
    {
        if (config('backup.status_in_database', false)) {
            $value = Database::value("SELECT value FROM app_settings WHERE name = 'backup_status'");
            $data = is_string($value) ? json_decode($value, true) : null;
            return is_array($data) ? $data : [];
        }
        $file = self::folder() . '/' . self::STATUS_FILE;
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($data) ? $data : [];
    }

    private static function writeStatus(array $status): void
    {
        if (config('backup.status_in_database', false)) {
            // The cloud website: its folders are emptied on every restart, so the outcome is kept in the database.
            Database::run("INSERT INTO app_settings (name, value) VALUES ('backup_status', :v) ON DUPLICATE KEY UPDATE value = VALUES(value)",
                ['v' => json_encode($status, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
            return;
        }
        $file = self::folder() . '/' . self::STATUS_FILE;
        $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($temp, json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        rename($temp, $file);   // replaced in one step, so it is never half written
    }

    /** Whether backups are made by PHP itself (backup.engine 'php': the cloud website has no mysqldump). */
    public static function usePhpEngine(): bool
    {
        return config('backup.engine', 'mysqldump') === 'php';
    }

    /**
     * Writes every table of the store database to $file as SQL, like mysqldump: for each table a DROP
     * TABLE / CREATE TABLE, then its records (one per line, binary data in hex), ending with the
     * "-- Dump completed" line. All tables are read from one consistent snapshot, on a connection of
     * its own, so a sale saved while the backup runs is either wholly in it or not at all.
     * The file loads with tools/restore.php on the store computer, and with tools/cloud-migrate.php.
     */
    public static function dumpWithPhp(string $file, ?PDO $pdo = null): void
    {
        $pdo ??= Database::connect();
        $out = fopen($file, 'wb');
        if ($out === false) {
            throw new RuntimeException('Cannot write the backup file.');
        }
        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
            fwrite($out, "-- Sari-Sari Store database backup (made by the system itself)\n-- Database: {$database}\n\n"
                . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET UNIQUE_CHECKS = 0;\n\n");
            $tables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name")
                ->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                if (preg_match('/^[A-Za-z0-9_]+$/', (string) $table) !== 1) {
                    continue;
                }
                $create = (string) $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM)[1];
                fwrite($out, "DROP TABLE IF EXISTS `{$table}`;\n{$create};\n\n");
                if ($table === 'sessions') {
                    continue;   // logins are not data: a restored backup starts with everyone logged out
                }
                $columns = $pdo->prepare('SELECT column_name, data_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position');
                $columns->execute([$table]);
                $binary = [];
                $names = [];
                foreach ($columns->fetchAll(PDO::FETCH_NUM) as [$column, $type]) {
                    $names[] = "`{$column}`";
                    $binary[] = in_array(strtolower((string) $type), ['blob', 'tinyblob', 'mediumblob', 'longblob', 'binary', 'varbinary'], true);
                }
                $rows = $pdo->query("SELECT * FROM `{$table}`", PDO::FETCH_NUM);
                $first = true;
                $count = 0;
                foreach ($rows as $row) {
                    $values = [];
                    foreach ($row as $i => $value) {
                        $values[] = match (true) {
                            $value === null => 'NULL',
                            $binary[$i] => $value === '' ? "''" : '0x' . bin2hex((string) $value),
                            is_int($value) || is_float($value) => (string) $value,
                            default => $pdo->quote((string) $value),
                        };
                    }
                    // A new INSERT every 200 records keeps each statement small.
                    if ($count % 200 === 0) {
                        fwrite($out, ($first ? '' : ";\n") . "INSERT INTO `{$table}` (" . implode(', ', $names) . ") VALUES\n");
                        $first = false;
                    } else {
                        fwrite($out, ",\n");
                    }
                    fwrite($out, '(' . implode(', ', $values) . ')');
                    $count++;
                }
                if (!$first) {
                    fwrite($out, ";\n\n");
                }
            }
            $pdo->commit();
            fwrite($out, "SET FOREIGN_KEY_CHECKS = 1;\nSET UNIQUE_CHECKS = 1;\n\n-- Dump completed on " . date('Y-m-d H:i:s') . "\n");
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fclose($out);
        }
    }

    /** The last few hundred bytes of a file. */
    private static function tail(string $file): string
    {
        $handle = fopen($file, 'rb');
        fseek($handle, max(0, (int) filesize($file) - 512));
        $tail = (string) stream_get_contents($handle);
        fclose($handle);
        return $tail;
    }

    /**
     * Runs a program without a shell. The password goes in MYSQL_PWD (read by the MariaDB tools),
     * so it never appears on a command line. $stdinFile is sent as the program's input.
     */
    public static function run(array $command, string $password = '', ?string $stdinFile = null): void
    {
        $env = getenv();
        if ($password !== '') {
            $env['MYSQL_PWD'] = $password;
        } else {
            unset($env['MYSQL_PWD']);
        }
        $descriptors = [0 => $stdinFile === null ? ['pipe', 'r'] : ['file', $stdinFile, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptors, $pipes, null, $env, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start ' . basename($command[0]) . '.');
        }
        if ($stdinFile === null) {
            fclose($pipes[0]);
        }
        stream_get_contents($pipes[1]);
        $errors = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException(basename($command[0]) . ' failed: ' . ($errors !== '' ? $errors : 'unknown error'));
        }
    }

    private static function info(int $photos): string
    {
        $ask = static function (string $sql): string {
            try {
                return (string) (Database::value($sql) ?? '?');
            } catch (\Throwable) {
                return '?';   // a table this database does not have (yet)
            }
        };
        $count = static fn (string $table): string => $ask("SELECT COUNT(*) FROM {$table}");
        return "Sari-Sari Store backup\n"
            . 'Made:      ' . date('Y-m-d H:i') . "\n"
            . 'Version:   ' . $ask('SELECT MAX(version) FROM schema_migrations') . "\n"
            . 'Products:  ' . $count('products') . "\n"
            . 'Customers: ' . $count('customers') . "\n"
            . 'Sales:     ' . $count('sales') . " (cash and utang)\n"
            . 'Payments:  ' . $count('customer_payments') . "\n"
            . 'Expenses:  ' . $count('expenses') . "\n"
            . "Photos:    {$photos}\n";
    }
}
