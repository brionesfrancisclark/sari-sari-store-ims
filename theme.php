<?php

declare(strict_types=1);

// Saves the light/dark choice made with the theme button. app.js sends it in the background
// (and has already switched the page); without JavaScript the form posts here and comes back.

use App\Core\Csrf;
use App\Core\Theme;

require __DIR__ . '/app/bootstrap.php';

if (!is_post()) {
    redirect('index.php');
}
Csrf::check();

$theme = post_value('theme');
$valid = in_array($theme, Theme::CHOICES, true);
if ($valid) {
    Theme::save($theme);
}

if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch') {
    http_response_code($valid ? 204 : 422);
    exit;
}
redirect(safe_internal_path(post_value('return')) ?? 'index.php');
