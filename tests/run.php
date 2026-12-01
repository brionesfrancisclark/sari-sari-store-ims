<?php

declare(strict_types=1);

/*
 * Automated tests for returns, repacks and backups (and the records they touch).
 *
 * They run against their own database, sarisari_test, which is dropped and created again on every
 * run, so the store's real data is never touched. MySQL must be running.
 *     C:\xampp\php\php.exe tests\run.php
 * If MariaDB's root account has a password, add:  --root-password=YOUR_PASSWORD
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

putenv('SARISARI_DB_NAME=sarisari_test');
// Backups made by the tests go to a folder of their own, never storage\backups.
$testBackups = sys_get_temp_dir() . '/sarisari-test-backups-' . getmypid();
putenv('SARISARI_BACKUP_DIR=' . $testBackups);
$rootPassword = '';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--root-password=')) {
        $rootPassword = substr($arg, 16);
    }
}

require dirname(__DIR__) . '/app/bootstrap.php';

if (config('db.name') !== 'sarisari_test') {
    fwrite(STDERR, "The tests must use the sarisari_test database.\n");
    exit(1);
}

$db = config('db');
$root = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $db['host'], $db['port']), 'root', $rootPassword,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec('DROP DATABASE IF EXISTS sarisari_test');
$command = [PHP_BINARY, APP_ROOT . '/tools/install-db.php'];
if ($rootPassword !== '') {
    $command[] = '--root-password=' . $rootPassword;
}
$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, APP_ROOT);
$installOutput = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
if (proc_close($process) !== 0) {
    fwrite(STDERR, "Could not create the test database:\n{$installOutput}");
    exit(1);
}

require __DIR__ . '/lib.php';
// The backup tests come last: they restore a backup over the test database.
foreach (['test_returns.php', 'test_repacks.php', 'test_mobile.php', 'test_backups.php'] as $file) {
    require __DIR__ . '/' . $file;
}
$code = t_summary();
foreach (glob($testBackups . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
    if (is_file($file)) {
        unlink($file);
    }
}
@rmdir($testBackups);
exit($code);
