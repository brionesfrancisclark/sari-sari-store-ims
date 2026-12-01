<?php
/**
 * Top of the pages shown before login (setup, login, forgot password). Set $pageTitle before including.
 *
 * @var string $pageTitle
 */

declare(strict_types=1);

use App\Core\Theme;

require_once APP_ROOT . '/app/Views/icons.php';
require_once APP_ROOT . '/app/Views/components.php';
$layoutTheme = Theme::fromCookie();
$storeName = (string) config('app.store_name');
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
</head>
<body class="auth-body" data-sw="<?= e(url('sw.php')) ?>" data-base="<?= e(url()) ?>">
<div class="auth-theme"><?= theme_toggle($layoutTheme) ?></div>
<main class="auth-card">
    <div class="auth-brand"><?= icon('store') ?><span><?= e($storeName) ?></span></div>
<?php require APP_ROOT . '/app/Views/partials/flash.php'; ?>
