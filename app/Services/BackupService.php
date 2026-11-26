<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use Phar;
use PharData;
use RuntimeException;

/**
 * Backups for moving the store to another computer (tools/backup.bat and tools/restore.bat).
 * A backup is one zip file in storage/backups:
 *   database.sql      every table and record (made by MariaDB's mysqldump)
 *   photos/...        the uploaded product photos (uploads/products)
 *   backup-info.txt   when it was made and what is in it
 * Zip files are written with PHP's built-in Phar, so no extra PHP extension is needed.
 */
final class BackupService
{
    public const FOLDER = 'storage/backups';
    public const PHOTO_NAME = '/^[0-9a-f]{32}\.(jpg|png|gif|webp)$/';
    private const PHOTO_FOLDER = 'uploads/products';

    /** Makes a backup of this computer's data and returns the zip file's full path. */
    public static function create(string $nameSuffix = ''): string
    {
        $db = config('db');
        $folder = APP_ROOT . '/' . self::FOLDER;
        if (!is_dir($folder)) {
            mkdir($folder, 0775, true);
        }
        $zipPath = $folder . '/sarisari-backup-' . date('Ymd-His') . $nameSuffix . '.zip';
        $sqlFile = $folder . '/.backup-' . bin2hex(random_bytes(6)) . '.sql';

        try {
            self::run([self::mysqlTool('mysqldump'), '--host=' . $db['host'], '--port=' . $db['port'], '--user=' . $db['user'],
                '--single-transaction', '--skip-triggers', '--default-character-set=utf8mb4', '--result-file=' . $sqlFile, $db['name']],
                (string) $db['password']);

            $photos = array_values(array_filter(
                glob(APP_ROOT . '/' . self::PHOTO_FOLDER . '/*') ?: [],
                static fn (string $file): bool => is_file($file) && preg_match(self::PHOTO_NAME, basename($file)) === 1
            ));
            $zip = new PharData($zipPath, 0, null, Phar::ZIP);
            $zip->addFile($sqlFile, 'database.sql');
            foreach ($photos as $photo) {
                $zip->addFile($photo, 'photos/' . basename($photo));
            }
            $zip->addFromString('backup-info.txt', self::info(count($photos)));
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
            $source = $sqlInZip;
        }

        $folder = APP_ROOT . '/' . self::FOLDER;
        if (!is_dir($folder)) {
            mkdir($folder, 0775, true);
        }
        $sql = $folder . '/.restore-' . bin2hex(random_bytes(6)) . '.sql';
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

    /** Full path of a MariaDB program from XAMPP (mysql, mysqldump), found next to this PHP. */
    public static function mysqlTool(string $name): string
    {
        foreach ([dirname(PHP_BINARY) . "/../mysql/bin/{$name}.exe", "C:/xampp/mysql/bin/{$name}.exe"] as $candidate) {
            if (is_file($candidate)) {
                return (string) realpath($candidate);
            }
        }
        throw new RuntimeException("Cannot find {$name}.exe of XAMPP's MySQL (looked in the mysql\\bin folder next to PHP).");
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
