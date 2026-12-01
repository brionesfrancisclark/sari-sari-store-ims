<?php
/**
 * Tags in <head> that let phones treat the system as an app: the web app manifest (name, icons,
 * colours, full-screen display), the home-screen icon for iPhone, and the colour of the
 * phone's status bar. Shared by the pages after login (header.php) and before it (auth-header.php).
 */

declare(strict_types=1);
?>
    <meta name="theme-color" content="#0f766e" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#0b1114" media="(prefers-color-scheme: dark)">
    <meta name="application-name" content="<?= e((string) config('app.store_name')) ?>">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="<?= e(mb_substr((string) config('app.store_name'), 0, 20)) ?>">
    <meta name="format-detection" content="telephone=no">
    <link rel="manifest" href="<?= e(url('manifest.php')) ?>">
    <link rel="apple-touch-icon" href="<?= e(asset('img/icons/apple-touch-icon.png')) ?>">
    <link rel="icon" href="<?= e(asset('img/icons/icon-192.png')) ?>" type="image/png" sizes="192x192">
