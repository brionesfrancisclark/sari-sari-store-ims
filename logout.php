<?php

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;

require __DIR__ . '/app/bootstrap.php';

// Logging out takes a POST from the app's own menu, so another website cannot log you out.
if (!is_post()) {
    redirect('index.php');
}
Csrf::check();
Auth::logout();
flash('success', 'You have been logged out.');
redirect('login.php');
