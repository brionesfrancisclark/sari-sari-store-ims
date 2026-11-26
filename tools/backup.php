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
 */

use App\Services\BackupService;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

try {
    $file = BackupService::create();
} catch (Throwable $e) {
    fwrite(STDERR, 'Backup failed: ' . $e->getMessage() . "\nIs MySQL started in the XAMPP Control Panel?\n");
    exit(1);
}

$size = number_format(filesize($file) / 1024, 1);
echo "Backup saved:\n  " . str_replace('/', DIRECTORY_SEPARATOR, $file) . " ({$size} KB)\n\n";
echo "Copy this file to a USB drive or Google Drive. A backup kept only on this computer is lost with it.\n";
echo "To move the store: on the other computer, run tools\\setup.bat, then drag this file onto tools\\restore.bat.\n";
