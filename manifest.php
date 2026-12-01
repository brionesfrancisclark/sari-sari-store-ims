<?php

declare(strict_types=1);

// The web app manifest: what a phone needs to install the system as an app (name, icons,
// colours, full-screen display, shortcuts). It holds no store data, so it needs no login.

define('APP_STATELESS', true);
require __DIR__ . '/app/bootstrap.php';

$name = (string) config('app.store_name');
// The name under the icon: the whole store name if short, else its first word, else its first 12 letters.
$firstWord = explode(' ', trim($name))[0];
$short = mb_strlen($name) <= 12 ? $name : (mb_strlen($firstWord) <= 12 ? $firstWord : mb_substr($name, 0, 12));
$icon = static fn (string $file, string $size, string $purpose = 'any'): array => [
    'src' => asset('img/icons/' . $file),
    'sizes' => $size,
    'type' => 'image/png',
    'purpose' => $purpose,
];
$shortcut = static fn (string $label, string $path): array => [
    'name' => $label,
    'url' => url($path),
    'icons' => [$icon('icon-192.png', '192x192')],
];

header('Content-Type: application/manifest+json; charset=utf-8');
echo json_encode([
    'id' => url(),
    'name' => $name,
    'short_name' => $short,
    'description' => 'Inventory, sales, utang and reports of ' . $name . '. Needs a connection to the store system.',
    'lang' => 'en',
    'start_url' => url('index.php'),
    'scope' => url(),
    'display' => 'standalone',
    'orientation' => 'any',
    'background_color' => '#f3f5f7',
    'theme_color' => '#0f766e',
    'icons' => [
        $icon('icon-192.png', '192x192'),
        $icon('icon-512.png', '512x512'),
        $icon('maskable-512.png', '512x512', 'maskable'),
    ],
    'shortcuts' => [
        $shortcut('New sale', 'sales/pos.php'),
        $shortcut('Record utang', 'utang/new.php'),
        $shortcut('Collect payment', 'payments/new.php'),
        $shortcut('Stock alerts', 'reports/inventory.php'),
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
