<?php

declare(strict_types=1);

namespace App\Core;

/**
 * The single administrator account and its login session.
 *
 * Only one account can exist: the setup page creates it once, and the admin table's
 * CHECK (id = 1) makes a second row impossible.
 */
final class Auth
{
    public const OK = 'ok';
    public const INVALID = 'invalid';
    public const LOCKED = 'locked';

    /** How long a password reset token works. */
    public const RESET_MINUTES = 15;

    /** Recovery codes use Crockford base32: no I, L, O or U, so nothing looks alike. 16 characters = 80 random bits. */
    private const RECOVERY_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    private const RECOVERY_LENGTH = 16;

    public const USERNAME_PATTERN = '/^[A-Za-z0-9._-]+$/';
    public const USERNAME_HINT = 'Use only letters, numbers, dots, dashes or underscores.';

    private static ?array $admin = null;
    private static ?bool $checked = null;

    public static function adminExists(): bool
    {
        return (int) Database::value('SELECT COUNT(*) FROM admin') > 0;
    }

    public static function createAdmin(string $username, string $password): void
    {
        Database::run(
            'INSERT INTO admin (id, username, password_hash) VALUES (1, :username, :hash)',
            ['username' => $username, 'hash' => password_hash($password, PASSWORD_DEFAULT)]
        );
    }

    /** Checks a login. Returns OK (and signs in), INVALID or LOCKED. */
    public static function attempt(string $username, string $password): string
    {
        $admin = Database::row(
            'SELECT username, password_hash, (locked_until IS NOT NULL AND locked_until > NOW()) AS is_locked
               FROM admin WHERE id = 1'
        );
        if ($admin === null) {
            return self::INVALID;
        }
        if ((int) $admin['is_locked'] === 1) {
            return self::LOCKED;
        }

        // password_verify always runs, so a wrong username takes as long to reject as a wrong password.
        $passwordOk = password_verify($password, $admin['password_hash']);
        if (!$passwordOk || strcasecmp($admin['username'], $username) !== 0) {
            return self::recordFailure();
        }

        $hash = $admin['password_hash'];
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $hash = password_hash($password, PASSWORD_DEFAULT);
        }
        Database::run(
            'UPDATE admin
                SET password_hash = :hash, failed_logins = 0, locked_until = NULL, last_login_at = NOW()
              WHERE id = 1',
            ['hash' => $hash]
        );
        self::startSession($hash);
        return self::OK;
    }

    /** Minutes until a locked login opens again (at least 1). */
    public static function lockMinutesLeft(): int
    {
        $seconds = (int) Database::value('SELECT TIMESTAMPDIFF(SECOND, NOW(), locked_until) FROM admin WHERE id = 1');
        return max(1, (int) ceil($seconds / 60));
    }

    /** Is the admin logged in on this browser? Also logs out an idle or outdated session. */
    public static function check(): bool
    {
        return self::$checked ??= self::validateSession();
    }

    /** Sends visitors who are not logged in to the login page (or to setup on the first run). */
    public static function requireLogin(): void
    {
        if (self::check()) {
            return;
        }
        if (!self::adminExists()) {
            redirect('setup.php');
        }
        if (!is_post()) {
            $_SESSION['intended'] = current_path();
        }
        redirect('login.php');
    }

    /** Where to go after logging in: the page that asked for the login, or the dashboard. */
    public static function intendedPath(): string
    {
        $path = safe_internal_path($_SESSION['intended'] ?? null);
        unset($_SESSION['intended']);
        return $path ?? url('index.php');
    }

    /** @return array{username: string, password_hash: string, last_login_at: ?string, theme: ?string, recovery_created_at: ?string}|null */
    public static function admin(): ?array
    {
        return self::$admin ??= Database::row(
            'SELECT username, password_hash, last_login_at, theme, recovery_created_at FROM admin WHERE id = 1'
        );
    }

    public static function username(): string
    {
        return (string) (self::admin()['username'] ?? '');
    }

    public static function verifyPassword(string $password): bool
    {
        $admin = self::admin();
        return $admin !== null && password_verify($password, $admin['password_hash']);
    }

    /**
     * Changes the password. This browser stays logged in; every other device is logged out.
     * Any password reset still open is cancelled.
     */
    public static function changePassword(string $newPassword): void
    {
        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
        Database::run('UPDATE admin SET password_hash = :hash WHERE id = 1', ['hash' => $hash]);
        self::revokeResetTokens();
        session_regenerate_id(true);
        $_SESSION['auth_fp'] = self::fingerprint($hash);
        self::$admin = null;
    }

    public static function changeUsername(string $username): void
    {
        Database::run('UPDATE admin SET username = :username WHERE id = 1', ['username' => $username]);
        self::$admin = null;
    }

    /**
     * Sets a new password from tools/reset-password.php, clears both lockouts and cancels any
     * password reset still open.
     */
    public static function resetPassword(string $newPassword): void
    {
        Database::run(
            'UPDATE admin SET password_hash = :hash, failed_logins = 0, locked_until = NULL,
                    recovery_failed = 0, recovery_locked_until = NULL
              WHERE id = 1',
            ['hash' => password_hash($newPassword, PASSWORD_DEFAULT)]
        );
        self::revokeResetTokens();
    }

    /** The saved light/dark choice, or null to follow the device. */
    public static function theme(): ?string
    {
        $theme = self::admin()['theme'] ?? null;
        return in_array($theme, ['light', 'dark'], true) ? $theme : null;
    }

    public static function setTheme(string $theme): void
    {
        Database::run('UPDATE admin SET theme = :theme WHERE id = 1', ['theme' => $theme]);
        self::$admin = null;
    }

    // ---------- Forgot password: recovery code and reset tokens ----------

    public static function hasRecoveryCode(): bool
    {
        return (self::admin()['recovery_created_at'] ?? null) !== null;
    }

    /**
     * Makes a new recovery code, which replaces the old one (that stops working), and cancels any
     * password reset still open. Only its hash is stored, so the code returned here ("7K2M-...")
     * must be shown to the admin now; it cannot be shown again.
     */
    public static function newRecoveryCode(): string
    {
        $code = '';
        for ($i = 0; $i < self::RECOVERY_LENGTH; $i++) {
            $code .= self::RECOVERY_ALPHABET[random_int(0, strlen(self::RECOVERY_ALPHABET) - 1)];
        }
        Database::run(
            'UPDATE admin SET recovery_code_hash = :hash, recovery_created_at = NOW(), recovery_failed = 0, recovery_locked_until = NULL
              WHERE id = 1',
            ['hash' => password_hash($code, PASSWORD_DEFAULT)]
        );
        self::revokeResetTokens();
        self::$admin = null;
        return implode('-', str_split($code, 4));
    }

    /** A recovery code as typed: letter case, spaces and dashes don't matter, and O, I and L count as 0, 1 and 1. */
    public static function normalizeRecoveryCode(string $code): string
    {
        $code = strtoupper((string) preg_replace('/[\s-]+/', '', $code));
        return strtr($code, ['O' => '0', 'I' => '1', 'L' => '1']);
    }

    /**
     * Checks the username and recovery code typed on the Forgot password page. Returns OK,
     * INVALID or LOCKED. Wrong tries are counted apart from wrong logins, so a login lockout
     * never blocks the way back in.
     */
    public static function checkRecoveryCode(string $username, string $code): string
    {
        $admin = Database::row(
            'SELECT username, recovery_code_hash,
                    (recovery_locked_until IS NOT NULL AND recovery_locked_until > NOW()) AS is_locked
               FROM admin WHERE id = 1'
        );
        if ($admin === null) {
            return self::INVALID;
        }
        if ((int) $admin['is_locked'] === 1) {
            return self::LOCKED;
        }
        $hash = $admin['recovery_code_hash'];
        $codeOk = $hash !== null && password_verify(self::normalizeRecoveryCode($code), $hash);
        if (!$codeOk || strcasecmp($admin['username'], $username) !== 0) {
            return self::recordRecoveryFailure();
        }
        Database::run('UPDATE admin SET recovery_failed = 0, recovery_locked_until = NULL WHERE id = 1');
        return self::OK;
    }

    /** Minutes until the Forgot password page opens again after too many wrong codes (at least 1). */
    public static function recoveryLockMinutesLeft(): int
    {
        $seconds = (int) Database::value('SELECT TIMESTAMPDIFF(SECOND, NOW(), recovery_locked_until) FROM admin WHERE id = 1');
        return max(1, (int) ceil($seconds / 60));
    }

    /**
     * Starts a password reset after the recovery code was accepted: a random single-use token that
     * works for RESET_MINUTES. Any earlier token is cancelled. Only the token's SHA-256 hash is
     * stored; the token itself goes into the new-password form and nowhere else.
     */
    public static function createResetToken(): string
    {
        $token = bin2hex(random_bytes(32));
        Database::transaction(static function () use ($token): void {
            self::revokeResetTokens();
            Database::run(
                'INSERT INTO password_resets (token_hash, expires_at) VALUES (:hash, NOW() + INTERVAL :minutes MINUTE)',
                ['hash' => hash('sha256', $token), 'minutes' => self::RESET_MINUTES]
            );
        });
        return $token;
    }

    /** Is this reset token still usable: known, not used, not cancelled and not expired? */
    public static function resetTokenIsValid(string $token): bool
    {
        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return false;
        }
        return (int) Database::value(
            'SELECT COUNT(*) FROM password_resets
              WHERE token_hash = :hash AND used_at IS NULL AND revoked_at IS NULL AND expires_at > NOW()',
            ['hash' => hash('sha256', $token)]
        ) === 1;
    }

    /**
     * Sets a new password with a reset token, all at once: the token is used up, any other open
     * token is cancelled, both lockouts are cleared, every device that was logged in is logged out
     * (its session was made with the old password), and the recovery code is replaced because it
     * has been used. Returns the new recovery code to show, or null if the token no longer works.
     */
    public static function completeReset(string $token, string $newPassword): ?string
    {
        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return null;
        }
        return Database::transaction(static function () use ($token, $newPassword): ?string {
            $reset = Database::row(
                'SELECT id FROM password_resets
                  WHERE token_hash = :hash AND used_at IS NULL AND revoked_at IS NULL AND expires_at > NOW()
                  FOR UPDATE',
                ['hash' => hash('sha256', $token)]
            );
            if ($reset === null) {
                return null;
            }
            Database::run('UPDATE password_resets SET used_at = NOW() WHERE id = :id', ['id' => (int) $reset['id']]);
            Database::run(
                'UPDATE admin SET password_hash = :hash, failed_logins = 0, locked_until = NULL WHERE id = 1',
                ['hash' => password_hash($newPassword, PASSWORD_DEFAULT)]
            );
            return self::newRecoveryCode();
        });
    }

    /** Cancels every password reset token that is still open. */
    public static function revokeResetTokens(): void
    {
        Database::run('UPDATE password_resets SET revoked_at = NOW() WHERE used_at IS NULL AND revoked_at IS NULL');
    }

    /** Ends the login. The browser gets a fresh, empty session (needed for the next form). */
    public static function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        self::$admin = null;
        self::$checked = false;
    }

    private static function validateSession(): bool
    {
        if (($_SESSION['admin_id'] ?? null) !== 1) {
            return false;
        }

        $idleMinutes = (int) config('app.idle_timeout_minutes', 60);
        if (time() - (int) ($_SESSION['last_activity'] ?? 0) > $idleMinutes * 60) {
            self::logout();
            flash('info', 'You were logged out after ' . plural($idleMinutes, 'minute') . ' without activity.');
            return false;
        }

        // A password change (here or with reset-password.php) ends every session made with the old one.
        $admin = self::admin();
        if ($admin === null || !hash_equals((string) ($_SESSION['auth_fp'] ?? ''), self::fingerprint($admin['password_hash']))) {
            self::logout();
            return false;
        }

        $_SESSION['last_activity'] = time();
        return true;
    }

    private static function recordFailure(): string
    {
        $max = (int) config('security.max_failed_logins', 5);
        // MariaDB applies SET assignments left to right, so locked_until must be set first.
        Database::run(
            'UPDATE admin
                SET locked_until  = IF(failed_logins + 1 >= :max1, NOW() + INTERVAL :minutes MINUTE, locked_until),
                    failed_logins = IF(failed_logins + 1 >= :max2, 0, failed_logins + 1)
              WHERE id = 1',
            ['max1' => $max, 'max2' => $max, 'minutes' => (int) config('security.lockout_minutes', 15)]
        );
        $locked = (int) Database::value('SELECT locked_until IS NOT NULL AND locked_until > NOW() FROM admin WHERE id = 1');
        return $locked === 1 ? self::LOCKED : self::INVALID;
    }

    private static function recordRecoveryFailure(): string
    {
        $max = (int) config('security.max_failed_logins', 5);
        Database::run(
            'UPDATE admin
                SET recovery_locked_until = IF(recovery_failed + 1 >= :max1, NOW() + INTERVAL :minutes MINUTE, recovery_locked_until),
                    recovery_failed       = IF(recovery_failed + 1 >= :max2, 0, recovery_failed + 1)
              WHERE id = 1',
            ['max1' => $max, 'max2' => $max, 'minutes' => (int) config('security.lockout_minutes', 15)]
        );
        $locked = (int) Database::value('SELECT recovery_locked_until IS NOT NULL AND recovery_locked_until > NOW() FROM admin WHERE id = 1');
        return $locked === 1 ? self::LOCKED : self::INVALID;
    }

    private static function startSession(string $passwordHash): void
    {
        session_regenerate_id(true);
        Csrf::rotate();
        $_SESSION['admin_id'] = 1;
        $_SESSION['auth_fp'] = self::fingerprint($passwordHash);
        $_SESSION['last_activity'] = time();
        self::$admin = null;
        self::$checked = true;
    }

    private static function fingerprint(string $passwordHash): string
    {
        return hash('sha256', $passwordHash);
    }
}
