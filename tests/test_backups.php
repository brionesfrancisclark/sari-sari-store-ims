<?php

declare(strict_types=1);

use App\Core\Database;
use App\Services\BackupService;
use App\Services\ConversionService;
use App\Services\ReturnService;

t_group('Backups');

/** Runs a PHP tool with the test database and backup folder; $input is typed into it. Returns [exit code, output]. */
function t_tool(string $script, array $args = [], string $input = ''): array
{
    $process = proc_open(
        array_merge([PHP_BINARY, APP_ROOT . '/' . $script], $args),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        APP_ROOT
    );
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($process), $output];
}

/** Uses another backup folder for $work, then switches back. */
function t_in_folder(string $folder, callable $work): void
{
    $previous = getenv('SARISARI_BACKUP_DIR');
    if (!is_dir($folder)) {
        mkdir($folder, 0775, true);
    }
    putenv('SARISARI_BACKUP_DIR=' . $folder);
    try {
        $work();
    } finally {
        putenv('SARISARI_BACKUP_DIR=' . $previous);
        foreach (glob($folder . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($folder);
    }
}

function t_write_status(array $status): void
{
    file_put_contents(BackupService::folder() . '/backup-status.json', json_encode($status));
}

t_test('A backup is made, checked and recorded as the last successful backup', function (): void {
    $path = BackupService::make('manual');
    t_true(is_file($path), 'the zip exists');
    t_true(preg_match(BackupService::FILE_NAME, basename($path)) === 1, 'named like a backup: ' . basename($path));
    BackupService::verify($path);   // throws if it cannot be read back
    $list = BackupService::list();
    t_eq(basename($path), $list[0]['name'], 'newest in the list');
    t_eq('manual', $list[0]['kind'], 'kind');
    $status = BackupService::status();
    t_eq(basename($path), $status['last_success']['file'], 'recorded as the last success');
    t_eq('ok', BackupService::health()['level'], 'health');
    $backup = BackupService::open($path);
    $sql = (string) file_get_contents($backup['sql']);
    unlink($backup['sql']);
    foreach (['sale_returns', 'sale_return_items', 'conversions', 'stock_movements', 'customer_payments'] as $table) {
        t_true(str_contains($sql, "CREATE TABLE `{$table}`"), "the backup holds the {$table} table");
    }
    t_true(str_contains($backup['info'], 'Checksum:  sha256 '), 'the info has the checksum');
    t_eq(null, BackupService::find('../../app/config.php'), 'only backup names are accepted for download');
    t_eq(null, BackupService::find('sarisari-backup-20260101-000000-evil.zip'), 'an unknown kind is refused');
});

t_test('A damaged backup is refused: its checksum no longer matches', function (): void {
    $path = BackupService::list()[0]['path'];
    $copy = BackupService::folder() . '/damaged-copy.zip';
    copy($path, $copy);
    $zip = new PharData($copy);
    $zip->addFromString('database.sql', str_replace('CREATE TABLE `products`', 'CREATE TABLE `products` ', file_get_contents("phar://{$copy}/database.sql")));
    unset($zip);
    t_throws(fn () => BackupService::open($copy), 'damaged', RuntimeException::class);
    $notBackup = BackupService::folder() . '/not-a-backup.zip';
    $other = new PharData($notBackup, 0, null, Phar::ZIP);
    $other->addFromString('hello.txt', 'hi');
    unset($other);
    t_throws(fn () => BackupService::open($notBackup), 'not a store backup', RuntimeException::class);
    unlink($copy);
    unlink($notBackup);
});

t_test('Only the newest 14 automatic backups are kept; backups made by hand are never removed', function (): void {
    t_in_folder(sys_get_temp_dir() . '/sarisari-prune-' . getmypid(), function (): void {
        $folder = BackupService::folder();
        for ($day = 1; $day <= 20; $day++) {
            touch(sprintf('%s/sarisari-backup-202611%02d-200000-auto.zip', $folder, $day));
        }
        touch($folder . '/sarisari-backup-20261101-090000-manual.zip');
        touch($folder . '/sarisari-backup-20261101-090000.zip');
        touch($folder . '/sarisari-backup-20261101-100000-before-restore.zip');
        t_eq(6, BackupService::prune($folder), 'removed');
        $left = array_map('basename', glob($folder . '/*-auto.zip'));
        t_eq(14, count($left), 'automatic backups kept');
        t_eq('sarisari-backup-20261107-200000-auto.zip', $left[0], 'the oldest kept is the 14th newest');
        t_true(is_file($folder . '/sarisari-backup-20261101-090000-manual.zip'), 'manual backup kept');
        t_true(is_file($folder . '/sarisari-backup-20261101-090000.zip'), 'older backup without a kind kept');
        t_true(is_file($folder . '/sarisari-backup-20261101-100000-before-restore.zip'), 'safety copy kept');
        t_eq(17, count(BackupService::list()), 'listed');
    });
});

t_test('Warnings: none yet, too old, failed', function (): void {
    t_in_folder(sys_get_temp_dir() . '/sarisari-health-' . getmypid(), function (): void {
        t_eq('danger', BackupService::health()['level'], 'no backup yet');
        t_true(str_contains(BackupService::health()['message'], 'No backup'), 'message for no backup');
        $at = static fn (int $hours): string => date('Y-m-d H:i:s', time() - $hours * 3600);
        t_write_status(['last_success' => ['at' => $at(2), 'file' => 'x.zip', 'kind' => 'auto', 'size' => 1]]);
        t_eq('ok', BackupService::health()['level'], '2 hours old');
        t_write_status(['last_success' => ['at' => $at(30), 'file' => 'x.zip', 'kind' => 'auto', 'size' => 1]]);
        t_eq('warning', BackupService::health()['level'], '30 hours old');
        t_true(str_contains(BackupService::health()['message'], '30 hours'), 'says how old');
        t_write_status(['last_success' => ['at' => $at(100), 'file' => 'x.zip', 'kind' => 'auto', 'size' => 1]]);
        t_eq('danger', BackupService::health()['level'], '4 days old');
        t_write_status(['last_success' => ['at' => $at(5), 'file' => 'x.zip', 'kind' => 'auto', 'size' => 1],
            'last_failure' => ['at' => $at(1), 'kind' => 'auto', 'message' => 'MySQL is not running']]);
        $health = BackupService::health();
        t_eq('danger', $health['level'], 'a failure after the last success');
        t_true(str_contains($health['message'], 'MySQL is not running'), 'shows the reason');
        t_write_status(['last_success' => ['at' => $at(1), 'file' => 'x.zip', 'kind' => 'auto', 'size' => 1],
            'last_failure' => ['at' => $at(5), 'kind' => 'auto', 'message' => 'old problem']]);
        t_eq('ok', BackupService::health()['level'], 'a failure before the last success no longer counts');
    });
});

t_test('Backups made before this version count until the first new one is recorded', function (): void {
    t_in_folder(sys_get_temp_dir() . '/sarisari-old-' . getmypid(), function (): void {
        $old = BackupService::folder() . '/sarisari-backup-' . date('Ymd-His', time() - 3600) . '.zip';
        touch($old);
        t_eq(basename($old), BackupService::status()['last_success']['file'] ?? null, 'the old backup is the last success');
        t_eq('ok', BackupService::health()['level'], 'an hour old');
        t_write_status(['last_failure' => ['at' => date('Y-m-d H:i:s'), 'kind' => 'auto', 'message' => 'x']]);
        t_eq('danger', BackupService::health()['level'], 'once something is recorded, the record counts');
    });
});

t_test('A failed backup is recorded, so the warning shows it', function (): void {
    t_in_folder(sys_get_temp_dir() . '/sarisari-fail-' . getmypid(), function (): void {
        // Every name the backup could use for the next few seconds is taken, so it cannot be saved.
        for ($s = 0; $s < 6; $s++) {
            touch(BackupService::folder() . '/sarisari-backup-' . date('Ymd-His', time() + $s) . '-manual.zip');
        }
        t_throws(fn () => BackupService::make('manual'), 'same name', RuntimeException::class);
        $health = BackupService::health();
        t_eq('danger', $health['level'], 'health after the failure');
        t_true($health['failure'] !== null, 'the failure is recorded');
    });
});

t_test('A backup folder that cannot be created never breaks a page: it shows as a backup warning', function (): void {
    $previous = getenv('SARISARI_BACKUP_DIR');
    putenv('SARISARI_BACKUP_DIR=/proc/no-such-place/backups');   // can never be created
    try {
        $health = BackupService::health();
        t_eq('danger', $health['level'], 'health level');
        t_true(str_contains($health['message'], 'cannot be created'), 'says why: ' . $health['message']);
        t_eq(null, BackupService::autoBackupIfDue(), 'the dashboard check returns quietly');
        t_throws(fn () => BackupService::make('manual'), 'cannot be created', RuntimeException::class);
    } finally {
        putenv('SARISARI_BACKUP_DIR=' . $previous);
    }
});

t_test('Two backups at the same time: the second is refused, not mixed into the first', function (): void {
    $lock = fopen(BackupService::folder() . '/.backup.lock', 'c');
    flock($lock, LOCK_EX);
    t_throws(fn () => BackupService::make('manual'), 'Another backup', RuntimeException::class);
    flock($lock, LOCK_UN);
    fclose($lock);
});

t_test('The automatic backup on opening the system: made when due, not again the same day', function (): void {
    t_in_folder(sys_get_temp_dir() . '/sarisari-auto-' . getmypid(), function (): void {
        $path = BackupService::autoBackupIfDue();
        t_true($path !== null && is_file($path), 'made when there was none');
        t_eq('auto', BackupService::list()[0]['kind'], 'kind');
        t_eq(null, BackupService::autoBackupIfDue(), 'not made again within a day');
        $at = date('Y-m-d H:i:s', time() - 25 * 3600);
        t_write_status(['last_success' => ['at' => $at, 'file' => 'x.zip', 'kind' => 'auto', 'size' => 1],
            'last_failure' => ['at' => date('Y-m-d H:i:s', time() - 600), 'kind' => 'auto', 'message' => 'x']]);
        unlink($path);
        t_eq(null, BackupService::autoBackupIfDue(), 'not retried within an hour of a failure');
    });
});

t_test('tools/backup.php --auto and --skip-if-recent (what Task Scheduler runs)', function (): void {
    [$code, $out] = t_tool('tools/backup.php', ['--auto']);
    t_eq(0, $code, 'exit code: ' . $out);
    t_true(str_contains($out, 'Backup saved and checked'), 'says it was checked');
    t_eq('auto', BackupService::list()[0]['kind'], 'an automatic backup');
    [$code, $out] = t_tool('tools/backup.php', ['--auto', '--skip-if-recent=20']);
    t_eq(0, $code, 'exit code');
    t_true(str_contains($out, 'No new backup needed'), 'skipped: ' . $out);
    [$code] = t_tool('tools/backup.php', ['--bogus']);
    t_eq(2, $code, 'unknown option refused');
});

t_test('Restore: refuses a damaged file, then restores a good backup safely', function (): void {
    // The data at backup time: one return and one repack among the records.
    $backupPath = BackupService::make('manual');
    $returnsAtBackup = (int) Database::value('SELECT COUNT(*) FROM sale_returns');
    $repacksAtBackup = (int) Database::value('SELECT COUNT(*) FROM conversions');
    t_true($returnsAtBackup > 0 && $repacksAtBackup > 0, 'the backup holds returns and repacks');

    // Changes after the backup, which the restore must take away.
    $late = t_product('Added after the backup', '10.00', '5.00', 3);

    $damaged = BackupService::folder() . '/sarisari-backup-20200101-000000-manual.zip';
    copy($backupPath, $damaged);
    $zip = new PharData($damaged);
    $zip->addFromString('database.sql', file_get_contents("phar://{$damaged}/database.sql") . "\n-- changed\n");
    unset($zip);
    [$code, $out] = t_tool('tools/restore.php', [$damaged], "YES\n");
    t_eq(1, $code, 'damaged backup refused');
    t_true(str_contains($out, 'damaged') && str_contains($out, 'Nothing was changed'), 'says why: ' . $out);
    t_true(Database::value('SELECT id FROM products WHERE id = :id', ['id' => $late]) !== null, 'the data is untouched');
    unlink($damaged);

    [$code, $out] = t_tool('tools/restore.php', [$backupPath], "no\n");
    t_eq(0, $code, 'cancel exit code');
    t_true(str_contains($out, 'Cancelled'), 'cancelled without YES');

    $before = count(BackupService::list());
    [$code, $out] = t_tool('tools/restore.php', [$backupPath], "YES\n");
    t_eq(0, $code, 'restore exit code: ' . $out);
    t_true(str_contains($out, 'checksum matches'), 'checked before loading');
    t_true(str_contains($out, 'Safety backup of the current data'), 'safety backup first');
    t_true(str_contains($out, 'Record checks: all passed'), 'record checks after restoring: ' . $out);
    t_eq($before + 1, count(BackupService::list()), 'one more backup: the safety copy');
    $safeties = array_values(array_filter(BackupService::list(), static fn (array $b): bool => $b['kind'] === 'before-restore'));
    t_eq(1, count($safeties), 'one safety copy');

    Database::disconnect();
    t_eq(null, Database::value('SELECT id FROM products WHERE id = :id', ['id' => $late]), 'the product added after the backup is gone');
    t_eq($returnsAtBackup, (int) Database::value('SELECT COUNT(*) FROM sale_returns'), 'returns restored');
    t_eq($repacksAtBackup, (int) Database::value('SELECT COUNT(*) FROM conversions'), 'repacks restored');
    t_records_ok('after restoring');

    // The safety copy can bring the replaced data back.
    $safety = $safeties[0]['path'];
    [$code, $out] = t_tool('tools/restore.php', [$safety], "YES\n");
    t_eq(0, $code, 'restoring the safety copy: ' . $out);
    Database::disconnect();
    t_true(Database::value('SELECT id FROM products WHERE id = :id', ['id' => $late]) !== null, 'the safety copy had the later product');
    t_records_ok('after restoring the safety copy');
    t_true(ReturnService::find((int) Database::value('SELECT MIN(id) FROM sale_returns')) !== null, 'returns readable');
    t_true(ConversionService::find((int) Database::value('SELECT MIN(id) FROM conversions')) !== null, 'repacks readable');
});
