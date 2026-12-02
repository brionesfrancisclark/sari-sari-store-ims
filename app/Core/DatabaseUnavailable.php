<?php

declare(strict_types=1);

namespace App\Core;

use PDOException;
use RuntimeException;

/** The database cannot be reached or is not set up. The message is written for the store owner. */
final class DatabaseUnavailable extends RuntimeException
{
    public static function from(PDOException $e): self
    {
        $code = (int) $e->getCode();
        if (config('app.behind_https_proxy', false)) {
            // The cloud website: the details are in the web host's log, never shown to visitors.
            error_log('Database connection failed: ' . $e->getMessage());
            return new self('The store database cannot be reached right now. Wait a minute, then reload this page. '
                . 'If it keeps happening, check the database settings (SARISARI_DB_...) in the web host\'s dashboard.', $code, $e);
        }
        $message = in_array($code, [1044, 1045, 1049], true)
            ? 'The store database is not set up on this computer, or its password does not match '
                . 'app/config.php. Double-click setup.bat in the system\'s tools folder (MySQL must be running), then reload this page.'
            : 'Cannot reach the database. Open the XAMPP Control Panel, start MySQL, then reload this page.';

        return new self($message, $code, $e);
    }
}
