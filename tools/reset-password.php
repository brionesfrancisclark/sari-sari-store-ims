<?php

declare(strict_types=1);

/*
 * Forgot the admin password AND lost the recovery code? On the store computer, double-click
 * tools\reset-password.bat, or run this in the project folder:
 *     C:\xampp\php\php.exe tools\reset-password.php
 *
 * It sets a random temporary password, clears any lockout, cancels any password reset still
 * open and shows the username. Log in with the temporary password, then set your own password
 * and create a new recovery code under Account. Every device that was logged in is logged out.
 */

use App\Core\Auth;
use App\Core\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

$username = Database::value('SELECT username FROM admin WHERE id = 1');
if ($username === null) {
    echo "There is no administrator account yet. Open the system in a browser to create one.\n";
    exit(1);
}

echo "Reset the password of '{$username}'? [y/N] ";
$answer = strtolower(trim((string) fgets(STDIN)));
if (!in_array($answer, ['y', 'yes'], true)) {
    echo "Cancelled. Nothing was changed.\n";
    exit(0);
}

// 12 random characters without look-alikes (0/O, 1/l/I), in groups of 4 so it is easy to type.
$alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
$characters = '';
for ($i = 0; $i < 12; $i++) {
    $characters .= $alphabet[random_int(0, strlen($alphabet) - 1)];
}
$temporary = implode('-', str_split($characters, 4));

Auth::resetPassword($temporary);

echo "\nUsername:           {$username}\n";
echo "Temporary password: {$temporary}\n\n";
echo "Log in with it, then go to Account to set your own password and create a new recovery code.\n";
