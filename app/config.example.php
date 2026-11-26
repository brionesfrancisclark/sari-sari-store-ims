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
        // true shows error details on screen. Keep false for daily use.
        'debug' => false,
    ],

    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        // Automated tests set SARISARI_DB_NAME to use their own database, so real data is never touched.
        'name' => getenv('SARISARI_DB_NAME') ?: 'sarisari',
        'user' => 'sarisari_app',
        'password' => '',
    ],

    'security' => [
        // Wrong passwords allowed before login locks, and for how long.
        'max_failed_logins' => 5,
        'lockout_minutes' => 15,
    ],
];
