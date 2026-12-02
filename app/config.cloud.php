<?php

/*
 * Settings for the cloud website (docs/CLOUD_DEPLOYMENT.md). The Docker image copies this file to
 * app/config.php. Every secret comes from the web host's environment variables (set in the host's
 * dashboard, never in GitHub): this file holds no password.
 *
 *   SARISARI_DATABASE_URL (TiDB Cloud's connection string), or SARISARI_DB_HOST, SARISARI_DB_PORT,
 *   SARISARI_DB_NAME, SARISARI_DB_USER, SARISARI_DB_PASSWORD
 *       the cloud database (TiDB Cloud). The connection is always encrypted and the server's
 *       certificate is checked.
 *   SARISARI_STORE_NAME      shown in the menu (optional)
 *   SARISARI_ALLOW_SETUP=1   only for a brand-new store with no data to bring over: lets the first
 *                            visitor create the admin account. Leave unset when moving existing data.
 */

$env = static function (string $name, string $default = ''): string {
    $value = getenv($name);
    return $value === false || trim($value) === '' ? $default : trim($value);
};

// Or one connection string, as TiDB Cloud's Connect button gives it:
// SARISARI_DATABASE_URL=mysql://USER:PASSWORD@HOST:4000/test  (the database name in it is not used:
// the store's own database is SARISARI_DB_NAME, "sarisari" unless set). Separate values win.
$url = parse_url($env('SARISARI_DATABASE_URL'));
$url = is_array($url) && in_array($url['scheme'] ?? '', ['mysql', 'mysqls', 'tidb'], true) ? $url : [];
$fromUrl = static fn (string $part): string => isset($url[$part]) ? rawurldecode((string) $url[$part]) : '';

return [
    'app' => [
        'store_name' => $env('SARISARI_STORE_NAME', 'Sari-Sari Store'),
        // The website's own address: https://<name>.onrender.com/
        'base_url' => '/',
        'timezone' => $env('SARISARI_TIMEZONE', 'Asia/Manila'),
        'idle_timeout_minutes' => (int) $env('SARISARI_IDLE_TIMEOUT_MINUTES', '60'),
        'debug' => false,
        'https_hosts' => [],
        // The web host's own HTTPS front end is the only way in (the app's port is not reachable
        // from the internet), so its X-Forwarded-Proto header can be trusted: plain http:// is
        // sent to https://, and login cookies are secure-only.
        'behind_https_proxy' => true,
        // Errors go to the web host's log viewer (the app's disk is wiped on every restart).
        'log_to_stderr' => true,
        'allow_web_setup' => $env('SARISARI_ALLOW_SETUP') === '1',
    ],

    'db' => [
        'host' => $env('SARISARI_DB_HOST', $fromUrl('host')),
        'port' => (int) $env('SARISARI_DB_PORT', $fromUrl('port') ?: '4000'),
        'name' => $env('SARISARI_DB_NAME', 'sarisari'),
        'user' => $env('SARISARI_DB_USER', $fromUrl('user')),
        'password' => $env('SARISARI_DB_PASSWORD', $fromUrl('pass')),
        // Encrypted connection; the certificate is checked against the system's trusted authorities.
        'ssl_ca' => $env('SARISARI_DB_SSL_CA', '/etc/ssl/certs/ca-certificates.crt'),
    ],

    // Logins and product photos are kept in the database (the web server keeps no files).
    'storage' => [
        'sessions' => 'database',
        'images' => 'database',
    ],

    'backup' => [
        // Backups are made by PHP itself (no mysqldump on the web server) and downloaded from the
        // Backups page: the copies on the web server are temporary.
        'engine' => 'php',
        'keep_auto' => 3,
        'copy_to' => '',
        'auto_on_open' => false,
        'status_in_database' => true,
        'warn_after_hours' => (int) $env('SARISARI_BACKUP_WARN_HOURS', '170'),
        'danger_after_hours' => (int) $env('SARISARI_BACKUP_DANGER_HOURS', '340'),
        'mysql_bin' => '',
    ],

    'security' => [
        'max_failed_logins' => 5,
        'lockout_minutes' => 15,
    ],
];
