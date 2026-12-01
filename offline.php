<?php

declare(strict_types=1);

// The page the installed app shows when the store system cannot be reached (no internet or Wi-Fi,
// the store computer is off, or XAMPP is stopped). The service worker keeps a copy of it. It holds
// no store data and saves nothing.

define('APP_STATELESS', true);
require __DIR__ . '/app/bootstrap.php';

$storeName = (string) config('app.store_name');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#0f766e">
    <title>No connection · <?= e($storeName) ?></title>
    <link rel="icon" href="<?= e(asset('img/logo.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body class="auth-body">
<main class="auth-card">
    <div class="auth-brand"><img src="<?= e(asset('img/logo.svg')) ?>" alt="" width="32" height="32"><span><?= e($storeName) ?></span></div>
    <h1 class="auth-title">No connection to the store system</h1>
    <p>This page could not be loaded. The app needs a connection to the store system for every page: sales, stock,
        utang and reports are always read from the store’s records, never from an old copy on this phone.</p>
    <p class="muted">Check that this phone has internet (or is on the store Wi-Fi), that the store computer is on with XAMPP’s
        Apache and MySQL started, and, away from the store, that the secure connection (Tailscale or Cloudflare) is on.</p>
    <p class="muted">Nothing was saved while there was no connection.</p>
    <p><a class="btn btn-primary btn-block" href="<?= e(url('index.php')) ?>">Try again</a></p>
</main>
</body>
</html>
