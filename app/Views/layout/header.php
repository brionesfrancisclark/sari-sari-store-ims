<?php
/**
 * Top of every page after login. Set $pageTitle and $activeNav before including, and
 * optionally $pageScripts (extra files in assets/, e.g. ['js/product-form.js']).
 *
 * @var string $pageTitle
 * @var string $activeNav
 * @var list<string> $pageScripts
 */

declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Theme;

require_once APP_ROOT . '/app/Views/icons.php';
require_once APP_ROOT . '/app/Views/components.php';
$storeName = (string) config('app.store_name');
$layoutTheme = Theme::forAdmin();
?>
<!doctype html>
<html lang="en"<?= Theme::attribute($layoutTheme) ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title><?= e($pageTitle) ?> · <?= e($storeName) ?></title>
    <link rel="icon" href="<?= e(asset('img/logo.svg')) ?>" type="image/svg+xml">
<?php require APP_ROOT . '/app/Views/partials/app-head.php'; ?>
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
    <script src="<?= e(asset('js/app.js')) ?>" defer></script>
<?php foreach ($pageScripts ?? [] as $pageScript): ?>
    <script src="<?= e(asset($pageScript)) ?>" defer></script>
<?php endforeach; ?>
</head>
<body class="has-bottom-nav" data-sw="<?= e(url('sw.php')) ?>" data-base="<?= e(url()) ?>">
<a class="skip-link" href="#content">Skip to content</a>
<aside class="sidebar" id="sidebar">
    <a class="brand" href="<?= e(url('index.php')) ?>"><?= icon('store') ?><span><?= e($storeName) ?></span></a>
    <?php require APP_ROOT . '/app/Views/layout/nav.php'; ?>
    <form class="sidebar-logout" method="post" action="<?= e(url('logout.php')) ?>">
        <?= Csrf::field() ?>
        <button class="nav-link" type="submit"><?= icon('logout') ?><span>Log out</span></button>
    </form>
</aside>
<div class="sidebar-backdrop" data-sidebar-close></div>
<?php require APP_ROOT . '/app/Views/layout/bottom-nav.php'; ?>
<div class="main">
    <header class="topbar">
        <button class="icon-btn menu-btn" type="button" data-sidebar-toggle aria-controls="sidebar" aria-expanded="false" aria-label="Menu"><?= icon('menu') ?></button>
        <h1 class="topbar-title"><?= e($pageTitle) ?></h1>
        <div class="topbar-meta">
            <time class="clock" datetime="<?= e(date('c')) ?>" title="Date and time on the store computer"><?= e(date('D, M j, Y · g:i A')) ?></time>
            <span class="user-chip"><?= icon('user') ?><span class="user-name"><?= e(Auth::username()) ?></span></span>
            <?= theme_toggle($layoutTheme) ?>
        </div>
    </header>
    <main class="content" id="content" tabindex="-1">
<div class="offline-banner" data-offline-banner role="status" hidden>No connection to the store system. Nothing can be saved until the connection is back.</div>
<?php require APP_ROOT . '/app/Views/partials/flash.php'; ?>
<?php if (!in_array($activeNav, ['backups', 'dashboard'], true) && ($layoutBackup = App\Services\BackupService::health())['level'] === 'danger'): ?>
    <div class="alert alert-error no-print" role="alert"><strong>Backup:</strong> <?= e($layoutBackup['message']) ?>
        <a href="<?= e(url('account/backups.php')) ?>">Backups</a></div>
<?php endif; ?>
