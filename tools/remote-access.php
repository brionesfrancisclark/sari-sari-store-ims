<?php

declare(strict_types=1);

/*
 * Phone access helper for the store computer (see docs/MOBILE_AND_REMOTE_ACCESS.md).
 * Double-click tools\remote-access.bat, or run in the project folder:
 *
 *   C:\xampp\php\php.exe tools\remote-access.php            checks everything and prints the phone addresses
 *   C:\xampp\php\php.exe tools\remote-access.php install    adds the app-only Apache site (port 8081, used by
 *                                                           Tailscale) and switches on page compression
 *
 * "install" changes only XAMPP's Apache settings, never the store data: it saves a copy of httpd.conf
 * first, tests the new settings with Apache, and puts the copy back if Apache does not accept them.
 * Options: --xampp=C:\xampp (if XAMPP is elsewhere), --http-port=80 (Apache's normal port).
 */

define('APP_STATELESS', true);
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;

if (PHP_SAPI !== 'cli') {
    exit('Run this from the command line.');
}

$options = [];
$command = 'check';
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(xampp|http-port)=(.+)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    } elseif ($arg !== '' && $arg[0] !== '-') {
        $command = $arg;
    }
}
$xampp = rtrim(str_replace('\\', '/', (string) ($options['xampp'] ?? dirname(APP_ROOT, 2))), '/');
$httpPort = (int) ($options['http-port'] ?? 80);
$appPath = str_replace('\\', '/', APP_ROOT);
$base = rtrim((string) config('app.base_url'), '/');   // e.g. /sarisari

$ok = static fn (string $text) => print("  [OK]   {$text}\n");
$warn = static fn (string $text) => print("  [!]    {$text}\n");
$fail = static fn (string $text) => print("  [FAIL] {$text}\n");
$info = static fn (string $text) => print("         {$text}\n");

match ($command) {
    'install' => install($xampp, $appPath, $ok, $fail, $info),
    'check' => check($xampp, $httpPort, $base, $ok, $warn, $fail, $info),
    default => exit("Unknown command '{$command}'. Use: check, or install.\n"),
};

// ---------------------------------------------------------------------------------------------

function install(string $xampp, string $appPath, callable $ok, callable $fail, callable $info): void
{
    echo "\nAdding the app-only Apache site for phones (port 8081, this computer only)\n\n";
    $httpdConf = "{$xampp}/apache/conf/httpd.conf";
    if (!is_file($httpdConf)) {
        $fail("XAMPP's Apache settings were not found at {$httpdConf}.");
        $info('If XAMPP is in another folder, run again with --xampp=D:\\xampp (your XAMPP folder).');
        exit(1);
    }
    $template = APP_ROOT . '/deploy/apache-remote-access.conf';
    $siteConf = "{$xampp}/apache/conf/extra/sarisari-remote.conf";
    $backup = $httpdConf . '.sarisari-backup-' . date('Ymd-His');
    $original = (string) file_get_contents($httpdConf);
    $hadSite = is_file($siteConf) ? (string) file_get_contents($siteConf) : null;

    // 1. The site, with this computer's real folder for the store system.
    $site = str_replace('C:/xampp/htdocs/sarisari', $appPath, (string) file_get_contents($template));
    file_put_contents($siteConf, $site);
    $ok("Wrote {$siteConf} (store system folder: {$appPath})");

    // 2. httpd.conf: include the site, switch on compression and headers. A copy is kept first.
    copy($httpdConf, $backup);
    $ok("Saved a copy of httpd.conf: {$backup}");
    $conf = $original;
    foreach (['deflate', 'filter', 'headers'] as $module) {
        $conf = preg_replace("/^#\\s*(LoadModule\\s+{$module}_module\\s)/m", '$1', $conf, 1, $count);
        if ($count > 0) {
            $ok("Switched on mod_{$module}");
        }
    }
    if (!preg_match('~^\s*Include\s+"?conf/extra/sarisari-remote\.conf"?~m', $conf)) {
        $conf = rtrim($conf) . "\n\n# Sari-Sari Store: app-only site for phones through Tailscale (tools/remote-access.php)\n"
            . "Include conf/extra/sarisari-remote.conf\n";
        $ok('Added "Include conf/extra/sarisari-remote.conf" at the end of httpd.conf');
    } else {
        $ok('httpd.conf already includes the site');
    }
    file_put_contents($httpdConf, $conf);

    // 3. Let Apache check the new settings; undo everything if it does not accept them.
    $httpd = is_file("{$xampp}/apache/bin/httpd.exe") ? "{$xampp}/apache/bin/httpd.exe" : null;
    if ($httpd !== null) {
        exec('"' . str_replace('/', DIRECTORY_SEPARATOR, $httpd) . '" -t 2>&1', $output, $code);
        if ($code !== 0) {
            file_put_contents($httpdConf, $original);
            $hadSite === null ? unlink($siteConf) : file_put_contents($siteConf, $hadSite);
            $fail('Apache did not accept the new settings, so everything was put back as it was:');
            foreach ($output as $line) {
                $info($line);
            }
            exit(1);
        }
        $ok('Apache checked the new settings: Syntax OK');
    } else {
        $info('(Apache could not be asked to check the settings here: httpd.exe not found.)');
    }

    echo "\nNext: in the XAMPP Control Panel click Stop, then Start, next to Apache.\n";
    echo "Then run this tool again without \"install\" to check everything.\n\n";
}

function check(string $xampp, int $httpPort, string $base, callable $ok, callable $warn, callable $fail, callable $info): void
{
    echo "\nSari-Sari Store: phone access check\n\n";

    echo "Store system\n";
    try {
        $admins = (int) Database::value('SELECT COUNT(*) FROM admin');
        $products = (int) Database::value('SELECT COUNT(*) FROM products');
        $sales = (int) Database::value('SELECT COUNT(*) FROM sales');
        $ok("Database '" . config('db.name') . "' reachable: {$admins} admin account, {$products} products, {$sales} sales");
        $ok('Phones use this same database and the same admin account (nothing to copy)');
    } catch (Throwable $e) {
        $fail('The database cannot be reached. Start MySQL in the XAMPP Control Panel. (' . $e->getMessage() . ')');
    }
    config('app.debug') ? $warn("'debug' is true in app\\config.php: set it to false before using a phone away from the store")
        : $ok('Error details hidden from browsers (debug is off)');

    echo "\nOn this computer\n";
    $home = http_get("http://127.0.0.1:{$httpPort}{$base}/login.php");
    $home['status'] === 200 ? $ok("http://localhost{$base}/ works (Apache is running)")
        : $fail("http://localhost{$base}/ does not answer. Start Apache in the XAMPP Control Panel.");

    echo "\nA. Phone on the same Wi-Fi (at the store)\n";
    $addresses = lan_addresses();
    if ($addresses === []) {
        $warn('No Wi-Fi/LAN address found. Run "ipconfig" and use the IPv4 Address of your Wi-Fi adapter.');
    }
    foreach ($addresses as $ip) {
        $info("http://{$ip}" . ($httpPort === 80 ? '' : ":{$httpPort}") . "{$base}/");
    }
    $info('(Not encrypted: only on your own private Wi-Fi. If the phone cannot open it, allow');
    $info(' "Apache HTTP Server" on Private networks in Windows Defender Firewall.)');

    echo "\nB. Phone anywhere, with HTTPS (Tailscale)\n";
    $site = http_get("http://127.0.0.1:8081{$base}/login.php");
    if ($site['status'] !== 200) {
        $fail('The app-only site on port 8081 is not running yet.');
        $info('Run: tools\\remote-access.bat install   then restart Apache in the XAMPP Control Panel.');
    } else {
        $ok('App-only site http://127.0.0.1:8081' . $base . '/ works');
        foreach (['/phpmyadmin/', '/dashboard/', '/'] as $path) {
            $blocked = http_get("http://127.0.0.1:8081{$path}")['status'];
            $blocked === 403 || $blocked === 404 ? $ok("{$path} is refused on the site phones use ({$blocked})")
                : $fail("{$path} answers {$blocked} on port 8081: phpMyAdmin or XAMPP pages could be reached. Do not start Tailscale Serve.");
        }
        $gz = http_get("http://127.0.0.1:8081{$base}/login.php", ['Accept-Encoding: gzip']);
        str_contains(strtolower($gz['headers']), 'content-encoding: gzip') ? $ok('Pages are compressed (faster on mobile data)')
            : $warn('Pages are not compressed. Run "tools\\remote-access.bat install" and restart Apache.');
    }
    $tailscale = find_tailscale();
    if ($tailscale === null) {
        $warn('Tailscale is not installed on this computer: get it from https://tailscale.com/download');
    } else {
        exec('"' . $tailscale . '" serve status 2>&1', $out, $code);
        $status = implode("\n", $out);
        if (preg_match('~(https://[a-z0-9.-]+\.ts\.net)\S*~i', $status, $m) && str_contains($status, '8081')) {
            $ok('Tailscale Serve is on. Phone address (Tailscale app switched on):');
            $info($m[1] . $base . '/');
            $host = (string) parse_url($m[1], PHP_URL_HOST);
            in_array($host, (array) config('app.https_hosts', []), true) ? $ok("{$host} is listed in https_hosts")
                : $warn("Add it to app\\config.php: 'https_hosts' => ['{$host}'],");
        } else {
            $warn('Tailscale Serve is not pointing at the store system yet. In Command Prompt (as administrator):');
            $info('tailscale serve --bg http://127.0.0.1:8081');
        }
    }

    echo "\nDatabase safety\n";
    $myIni = "{$xampp}/mysql/bin/my.ini";
    if (is_file($myIni)) {
        preg_match('/^\s*bind-address\s*=\s*(\S+)/mi', (string) file_get_contents($myIni), $bind);
        ($bind[1] ?? '') === '127.0.0.1' ? $ok('MySQL accepts connections from this computer only')
            : $warn('MySQL also listens on the network. Safer: in ' . $myIni . ' under [mysqld] add "bind-address=127.0.0.1", then restart MySQL.');
    }
    $info('Never forward ports 80, 443 or 3306 on your router, and never use "tailscale funnel".');
    echo "\n";
}

/** @return array{status: int, headers: string} */
function http_get(string $url, array $headers = []): array
{
    $context = stream_context_create(['http' => [
        'method' => 'GET', 'timeout' => 5, 'ignore_errors' => true, 'follow_location' => 0,
        'header' => $headers, 'proxy' => '',
    ]]);
    $body = @file_get_contents($url, false, $context);
    $responseHeaders = $http_response_header ?? [];
    $status = preg_match('~^HTTP/\S+\s+(\d+)~', $responseHeaders[0] ?? '', $m) ? (int) $m[1] : 0;
    return ['status' => $body === false && $status === 0 ? 0 : $status, 'headers' => implode("\n", $responseHeaders)];
}

/** This computer's private network addresses (Wi-Fi or cable), e.g. 192.168.1.5. @return list<string> */
function lan_addresses(): array
{
    $all = gethostbynamel((string) gethostname()) ?: [];
    if (PHP_OS_FAMILY === 'Windows') {
        exec('ipconfig', $lines);
        foreach ($lines as $line) {
            if (preg_match('/IPv4[^:]*:\s*([\d.]+)/', $line, $m)) {
                $all[] = $m[1];
            }
        }
    }
    $private = array_filter(array_unique($all), static fn (string $ip): bool =>
        preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $ip) === 1);
    return array_values($private);
}

function find_tailscale(): ?string
{
    foreach (['C:\\Program Files\\Tailscale\\tailscale.exe', '/usr/bin/tailscale', '/usr/local/bin/tailscale'] as $path) {
        if (is_file($path)) {
            return $path;
        }
    }
    return null;
}
