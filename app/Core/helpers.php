<?php

declare(strict_types=1);

/*
 * Small global helpers for pages and views.
 */

/** A setting from app/config.php, e.g. config('db.host'). */
function config(?string $key = null, mixed $default = null): mixed
{
    static $config = null;
    $config ??= require APP_ROOT . '/app/config.php';

    if ($key === null) {
        return $config;
    }
    $value = $config;
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

/** Escape text for HTML. Every value printed in a page goes through this. */
function e(string|int|float|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Path to a page of this app: url('account/index.php') gives /sarisari/account/index.php */
function url(string $path = ''): string
{
    return rtrim((string) config('app.base_url'), '/') . '/' . ltrim($path, '/');
}

/** Path to a file in assets/, stamped with its last change so browsers load new versions. */
function asset(string $path): string
{
    $path = ltrim($path, '/');
    $file = APP_ROOT . '/assets/' . $path;
    return url('assets/' . $path) . '?v=' . (is_file($file) ? filemtime($file) : 0);
}

/** Send the browser to a page of this app and stop. */
function redirect(string $path): never
{
    header('Location: ' . (str_starts_with($path, '/') ? $path : url($path)), true, 303);
    exit;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/** A positive whole number from the address bar (?id=5), or null when missing or invalid. */
function query_int(string $key): ?int
{
    $value = $_GET[$key] ?? null;
    return is_string($value) && preg_match('/^[1-9]\d{0,9}$/', $value) === 1 ? (int) $value : null;
}

/** Text from the address bar (?q=tuna), trimmed ('' when missing). */
function query_string(string $key): string
{
    $value = $_GET[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

/** A date from the address bar (?from=2026-11-01) in YYYY-MM-DD form, or null when missing or invalid. */
function query_date(string $key): ?string
{
    $value = query_string($key);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
}

/** A submitted form value as text ('' when missing or not text). Not trimmed. */
function post_value(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? $value : '';
}

/** The path if it points inside this app, otherwise null. Stops redirects to other sites. */
function safe_internal_path(mixed $path): ?string
{
    if (!is_string($path)) {
        return null;
    }
    $base = rtrim((string) config('app.base_url'), '/') . '/';
    if (!str_starts_with($path, $base) || str_starts_with($path, '//') || str_contains($path, '\\')) {
        return null;
    }
    return $path;
}

/** The current page's address, for sending the browser back to it. */
function current_path(): string
{
    return safe_internal_path($_SERVER['REQUEST_URI'] ?? null) ?? url('index.php');
}

/** Show a message on the next page. Types: success, error, warning, info. */
function flash(string $type, string $message): void
{
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
}

/** @return list<array{type: string, message: string}> */
function take_flashes(): array
{
    $messages = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $messages;
}

/** The error message under a form field, if it has one. */
function field_error(array $errors, string $field): string
{
    if (!isset($errors[$field])) {
        return '';
    }
    return '<p class="field-error" id="' . e($field) . '-error">' . e($errors[$field]) . '</p>';
}

/** Marks a form field as invalid and links it to its error message. */
function invalid_attr(array $errors, string $field): string
{
    return isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="' . e($field) . '-error"' : '';
}

/** plural(1, 'minute') gives "1 minute"; plural(15, 'minute') gives "15 minutes". */
function plural(int $count, string $singular, ?string $plural = null): string
{
    return $count . ' ' . ($count === 1 ? $singular : ($plural ?? $singular . 's'));
}

/** A database date and time for display, e.g. "Nov 25, 2026 3:45 PM". */
function format_datetime(?string $value, string $format = 'M j, Y g:i A'): string
{
    return ($value === null || $value === '') ? '—' : (new DateTimeImmutable($value))->format($format);
}

/** A sale's receipt number: cash sale 123 is "S-000123", utang 123 is "U-000123" (one number sequence). */
function sale_number(int $id, string $type = 'cash'): string
{
    return ($type === 'credit' ? 'U-' : 'S-') . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
}

/** A payment's receipt number: payment 45 is "P-000045". */
function payment_number(int $id): string
{
    return 'P-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
}

/** A customer's number: customer 12 is "C-0012". */
function customer_number(int $id): string
{
    return 'C-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
}

function is_https(): bool
{
    return !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
}

function not_found(string $message): never
{
    render_error_page(404, 'Not found', $message);
}

/** A plain error page without the menu, so it still works when the rest of the layout cannot. */
function render_error_page(int $status, string $title, string $message): never
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "{$title}: {$message}\n");
        exit(1);
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
    }
    // The theme comes from this device's cookie only: the database may be the thing that failed.
    $theme = $_COOKIE['sarisari_theme'] ?? null;
    echo '<!doctype html><html lang="en"' . (in_array($theme, ['light', 'dark'], true) ? ' data-theme="' . $theme . '"' : '') . '><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($title) . '</title>'
        . '<link rel="stylesheet" href="' . e(asset('css/app.css')) . '"></head>'
        . '<body class="auth-body"><main class="auth-card">'
        . '<h1 class="auth-title">' . e($title) . '</h1>'
        . '<p>' . e($message) . '</p>'
        . '<p><a class="btn btn-secondary" href="' . e(url('index.php')) . '">Go to the dashboard</a></p>'
        . '</main></body></html>';
    exit;
}
