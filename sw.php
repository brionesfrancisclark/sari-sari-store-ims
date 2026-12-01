<?php

declare(strict_types=1);

// The service worker of the installed app. Served by PHP so it knows the system's address and
// the current version of every static file. What it does:
//   - keeps the static files (styles, scripts, icons) on the phone, so the app opens fast;
//   - NEVER keeps a page or any store data: every page, figure and form goes to the store
//     system every time, so phone and computer always show the same records;
//   - when the store system cannot be reached, shows the "No connection" page instead of the
//     browser's error. Forms (POST) are never touched: without a connection nothing is saved.

define('APP_STATELESS', true);
require __DIR__ . '/app/bootstrap.php';

$files = array_merge(
    glob(APP_ROOT . '/assets/css/*.css') ?: [],
    glob(APP_ROOT . '/assets/js/*.js') ?: [],
    glob(APP_ROOT . '/assets/img/*.svg') ?: [],
    glob(APP_ROOT . '/assets/img/icons/*.png') ?: [],
);
$precache = array_map(static fn (string $file): string => asset(substr($file, strlen(APP_ROOT . '/assets/'))), $files);
$offline = url('offline.php');
$precache[] = $offline;
// A new version of any file (or of this worker) gives a new cache name, so phones update by themselves.
$version = substr(hash('sha256', implode('|', $precache) . '|' . filemtime(__FILE__) . '|' . filemtime(__DIR__ . '/offline.php')), 0, 12);

header('Content-Type: text/javascript; charset=utf-8');
header('Service-Worker-Allowed: ' . url());
$json = static fn (mixed $value): string => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_THROW_ON_ERROR);
?>
'use strict';

const CACHE = 'sarisari-static-<?= $version ?>';
const ASSETS = <?= $json(url('assets/')) ?>;
const OFFLINE = <?= $json($offline) ?>;
const PRECACHE = <?= $json($precache) ?>;

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(PRECACHE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((names) => Promise.all(names.filter((name) => name.startsWith('sarisari-static-') && name !== CACHE).map((name) => caches.delete(name))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') {
        return; // forms and saves always go straight to the store system
    }
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) {
        return;
    }
    if (request.mode === 'navigate') {
        // Pages: always from the store system (never a stored copy); "No connection" page if it cannot be reached.
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE)));
        return;
    }
    if (url.pathname.startsWith(ASSETS)) {
        // Static files carry their version in the address (?v=...), so a kept copy is never out of date.
        event.respondWith(caches.match(request).then((kept) => kept || fetch(request).then((response) => {
            if (response.ok) {
                const copy = response.clone();
                caches.open(CACHE).then((cache) => cache.put(request, copy));
            }
            return response;
        })));
    }
    // Anything else (photos, downloads, backups): straight to the store system, nothing kept.
});
