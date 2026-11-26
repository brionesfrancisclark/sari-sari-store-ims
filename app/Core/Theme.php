<?php

declare(strict_types=1);

namespace App\Core;

/**
 * The light/dark theme. The admin's choice is saved on the account (so it comes back after
 * logging out and in, on any device) and in a cookie on this device (so the login page, shown
 * before anyone is logged in, uses it too). No choice yet means: follow the device's setting.
 */
final class Theme
{
    public const CHOICES = ['light', 'dark'];
    private const COOKIE = 'sarisari_theme';

    /** For pages after login: the admin's saved theme, else this device's. Null = follow the device. */
    public static function forAdmin(): ?string
    {
        return Auth::theme() ?? self::fromCookie();
    }

    /** For pages before login and error pages: this device's last theme. */
    public static function fromCookie(): ?string
    {
        $theme = $_COOKIE[self::COOKIE] ?? null;
        return is_string($theme) && in_array($theme, self::CHOICES, true) ? $theme : null;
    }

    /** Saves a choice: on this device always, and on the account when logged in. */
    public static function save(string $theme): void
    {
        self::remember($theme);
        if (Auth::check()) {
            Auth::setTheme($theme);
        }
    }

    /**
     * Right after logging in: a theme saved on the account wins and is copied to this device;
     * otherwise a choice made on the login page becomes the account's.
     */
    public static function afterLogin(): void
    {
        $saved = Auth::theme();
        if ($saved !== null) {
            self::remember($saved);
        } elseif (($device = self::fromCookie()) !== null) {
            Auth::setTheme($device);
        }
    }

    /** The attribute for <html>: ' data-theme="dark"', or '' to follow the device. */
    public static function attribute(?string $theme): string
    {
        return $theme === null ? '' : ' data-theme="' . $theme . '"';
    }

    private static function remember(string $theme): void
    {
        if (!headers_sent()) {
            setcookie(self::COOKIE, $theme, [
                'expires' => time() + 400 * 86400,
                'path' => rtrim((string) config('app.base_url'), '/') . '/',
                'secure' => is_https(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        $_COOKIE[self::COOKIE] = $theme;
    }
}
