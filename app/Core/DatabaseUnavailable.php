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
        $message = in_array($code, [1044, 1045, 1049], true)
            ? 'The store database is not set up on this computer, or its password does not match '
                . 'app/config.php. In the project folder, run: C:\xampp\php\php.exe tools\install-db.php'
            : 'Cannot reach the database. Open the XAMPP Control Panel, start MySQL, then reload this page.';

        return new self($message, $code, $e);
    }
}
