<?php

declare(strict_types=1);

/*
 * Every page and command-line tool starts here: settings, time zone, error handling,
 * class loading, and (for web requests) the session and security headers.
 */

define('APP_ROOT', dirname(__DIR__));

require __DIR__ . '/Core/helpers.php';

foreach (['storage/logs', 'storage/sessions'] as $dir) {
    if (!is_dir(APP_ROOT . '/' . $dir)) {
        mkdir(APP_ROOT . '/' . $dir, 0775, true);
    }
}

date_default_timezone_set((string) config('app.timezone', 'Asia/Manila'));

// Every error goes to storage/logs/php-errors.log. Details are never shown in the
// browser unless debug is switched on in app/config.php.
error_reporting(E_ALL);
ini_set('log_errors', '1');
// The cloud website (app.log_to_stderr) sends them to the web host's log viewer instead.
ini_set('error_log', config('app.log_to_stderr', false) ? 'php://stderr' : APP_ROOT . '/storage/logs/php-errors.log');
ini_set('display_errors', PHP_SAPI === 'cli' || config('app.debug') ? '1' : '0');

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

// Warnings and notices stop the request, so a calculation never carries on with bad data.
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
        error_log("Deprecated: {$message} in {$file}:{$line}");
        return true;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

set_exception_handler(static function (Throwable $e): void {
    error_log((string) $e);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
        exit(1);
    }
    if ($e instanceof App\Core\DatabaseUnavailable) {
        render_error_page(503, 'Database not available', $e->getMessage());
    }
    // Unknown table or column: the code is newer than the database.
    if ($e instanceof PDOException && in_array($e->getCode(), ['42S02', '42S22'], true)) {
        render_error_page(503, 'Database needs an update', 'This version of the system needs a database update. '
            . 'Your data will be kept. ' . (config('app.behind_https_proxy', false)
                ? 'Restart the website in the web host\'s dashboard: it updates the database when it starts.'
                : 'In the project folder, run: C:\xampp\php\php.exe tools\install-db.php'));
    }
    $details = config('app.debug') ? ' Details: ' . $e->getMessage() : '';
    render_error_page(
        500,
        'Something went wrong',
        'Please go back and try again. If it keeps happening, the details are in '
            . (config('app.log_to_stderr', false) ? "the web host's log." : 'storage/logs/php-errors.log.') . $details
    );
});

if (PHP_SAPI !== 'cli') {
    ob_start();

    // The cloud website: plain http:// goes to https:// (the web host's front end says which was used).
    if (config('app.behind_https_proxy', false) && !is_https() && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        header('Location: https://' . preg_replace('/[^A-Za-z0-9.:-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''))
            . (string) ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }

    if (config('storage.sessions', 'files') === 'database') {
        // The cloud website keeps no files between restarts: logins are kept in the database.
        App\Core\DatabaseSessionHandler::register();
    } else {
        // The app keeps its own sessions: XAMPP's shared session folder is cleaned up after 24 minutes.
        session_save_path(APP_ROOT . '/storage/sessions');
    }
    session_name('SARISARI_SESSION');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', (string) ((int) config('app.idle_timeout_minutes', 60) * 60 + 600));
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => rtrim((string) config('app.base_url'), '/') . '/',
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    // The app's manifest, service worker and offline page (APP_STATELESS) hold no data and need no session.
    if (!defined('APP_STATELESS')) {
        session_start();
    }

    // Only this app's own scripts may run. Images may also come from web links (product images)
    // and blob: (the preview of a photo before upload). No framing by other sites; no caching.
    // The app manifest and the service worker must come from this site too.
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
        . "img-src 'self' data: blob: https: http:; manifest-src 'self'; worker-src 'self'; form-action 'self'; "
        . "frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
    // Reached over HTTPS (directly or through a secure tunnel, see is_https()): browsers keep using HTTPS for this address.
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store');
    header_remove('X-Powered-By');   // do not tell visitors which PHP version runs here
}
