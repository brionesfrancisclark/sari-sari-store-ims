<?php

declare(strict_types=1);

/*
 * Makes a backup of all the store's data: every record and the product photos, in one zip file
 * in storage\backups. Copy that file to a USB drive or Google Drive to keep it safe, or to move
 * the store to another computer (there, use tools\restore.bat).
 *
 * Double-click tools\backup.bat, or run this in the project folder:
 *     C:\xampp\php\php.exe tools\backup.php
 * MySQL must be running in the XAMPP Control Panel.
 *
 * Windows Task Scheduler runs it every day with --auto (see tools\schedule-backup.bat):
 *   --auto                  an automatic backup: only the newest copies of these are kept
 *   --skip-if-recent=HOURS  do nothing if the last backup is younger than HOURS (for the run after logging on)
 * Every backup is read back and checked, and its outcome is shown on the Backups page in the browser.
 */

use App\Services\BackupService;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

$kind = 'manual';
$skipIfRecent = null;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--auto') {
        $kind = 'auto';
    } elseif (preg_match('/^--skip-if-recent=(\d{1,4})$/', $arg, $m) === 1) {
        $skipIfRecent = (int) $m[1];
    } else {
        fwrite(STDERR, "Unknown option: {$arg}\n");
        exit(2);
    }
}

if ($skipIfRecent !== null) {
    $last = BackupService::status()['last_success']['at'] ?? null;
    if ($last !== null && strtotime($last) > time() - $skipIfRecent * 3600) {
        echo "The last backup was made " . date('M j, Y g:i A', strtotime($last)) . ". No new backup needed yet.\n";
        exit(0);
    }
}

try {
    $file = BackupService::make($kind);
} catch (Throwable $e) {
    fwrite(STDERR, 'Backup failed: ' . $e->getMessage() . "\nIs MySQL started in the XAMPP Control Panel?\n");
    exit(1);
}

$size = number_format(filesize($file) / 1024, 1);
echo "Backup saved and checked:\n  " . str_replace('/', DIRECTORY_SEPARATOR, $file) . " ({$size} KB)\n";
$copyError = BackupService::status()['copy_error'] ?? null;
if ($copyError !== null) {
    echo "Warning: {$copyError}\n";
} elseif ((string) config('backup.copy_to', '') !== '') {
    echo 'A second copy was saved in ' . config('backup.copy_to') . "\n";
}
echo "\nCopy this file to a USB drive or Google Drive. A backup kept only on this computer is lost with it.\n";
echo "To move the store: on the other computer, run tools\\setup.bat, then drag this file onto tools\\restore.bat.\n";
