<?php

declare(strict_types=1);

namespace App\Core;

/**
 * A one-time token for forms that record something (stock out, adjustments). Each form gets a
 * fresh token; it can be used once, so a double-click, a refresh or the Back button cannot save
 * the same entry twice.
 */
final class OnceToken
{
    private const KEY = '_once';
    private const KEEP = 50;

    /** The hidden input for the form, with a new token. */
    public static function field(): string
    {
        $token = bin2hex(random_bytes(16));
        $tokens = $_SESSION[self::KEY] ?? [];
        $tokens[$token] = time();
        $_SESSION[self::KEY] = array_slice($tokens, -self::KEEP, null, true);
        return '<input type="hidden" name="_once" value="' . $token . '">';
    }

    /** True the first time the submitted token is used, false after that (or if it is unknown). */
    public static function consume(): bool
    {
        $token = $_POST['_once'] ?? null;
        if (!is_string($token) || !isset($_SESSION[self::KEY][$token])) {
            return false;
        }
        unset($_SESSION[self::KEY][$token]);
        return true;
    }
}
