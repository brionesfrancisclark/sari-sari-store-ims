<?php

/*
 * Copy this file to app/config.php and set db.password to a long random password of your own.
 * app/config.php stays on this computer only (it is listed in .gitignore).
 * (The app/ folder is blocked from the browser.)
 */

return [
    'app' => [
        // Shown in the menu and the browser tab.
        'store_name' => 'Sari-Sari Store',
        // The folder in the address bar: http://localhost/sarisari
        'base_url' => '/sarisari',
        'timezone' => 'Asia/Manila',
        // Log out after this many minutes without any activity.
        'idle_timeout_minutes' => 60,
        // true shows error details on screen. Keep false for daily use, and always when the system
        // can be reached from outside the store.
        'debug' => false,
        // Addresses that reach this system only through a secure tunnel on this computer (see
        // docs/MOBILE_AND_REMOTE_ACCESS.md), e.g. 'store-pc.tail1234.ts.net' or 'tindahan.example.com'.
        // Requests under these names get secure-only login cookies. Leave empty if not used.
        'https_hosts' => [],
    ],

    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        // Automated tests set SARISARI_DB_NAME to use their own database, so real data is never touched.
        'name' => getenv('SARISARI_DB_NAME') ?: 'sarisari',
        'user' => 'sarisari_app',
        'password' => '',
    ],

    // Backups (see the Backups page in the system, and tools\schedule-backup.bat).
    'backup' => [
        // How many automatic backups to keep in storage\backups (older ones are removed). Backups made by hand are always kept.
        'keep_auto' => 14,
        // Also save every backup in this folder, e.g. 'D:\\SariSariBackups' (a USB drive) or a Google Drive folder. '' = off.
        'copy_to' => '',
        // Make the daily backup when the dashboard is opened and the last backup is more than a day old.
        'auto_on_open' => true,
        // Warn when the last backup is older than this many hours; show it in red after danger_after_hours.
        'warn_after_hours' => 26,
        'danger_after_hours' => 72,
        // The folder with mysqldump.exe, only if the system cannot find XAMPP's (e.g. 'C:\\xampp\\mysql\\bin').
        'mysql_bin' => '',
    ],

    'security' => [
        // Wrong passwords allowed before login locks, and for how long.
        'max_failed_logins' => 5,
        'lockout_minutes' => 15,
    ],
];
