<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Protects forms from cross-site request forgery: every POST must carry the random
 * token stored in this browser's session, which other websites cannot read.
 */
final class Csrf
{
    private const KEY = '_csrf';

    public static function token(): string
    {
        $token = $_SESSION[self::KEY] ?? null;
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $_SESSION[self::KEY] = $token;
        }
        return $token;
    }

    /** The hidden input that goes inside every POST form. */
    public static function field(): string
    {
        return '<input type="hidden" name="' . self::KEY . '" value="' . e(self::token()) . '">';
    }

    /** Stops a POST whose token is missing or wrong, and sends the browser back to the form. */
    public static function check(): void
    {
        // PHP drops the whole form when an upload is bigger than its post_max_size.
        if ($_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            flash('error', 'That upload was too large. Images can be up to 5 MB.');
            redirect(current_path());
        }
        $sent = $_POST[self::KEY] ?? null;
        if (is_string($sent) && hash_equals(self::token(), $sent)) {
            return;
        }
        flash('error', 'This form had expired. Please try again.');
        redirect(current_path());
    }

    /** A new token after login, so a token from before login is useless afterwards. */
    public static function rotate(): void
    {
        unset($_SESSION[self::KEY]);
    }
}
