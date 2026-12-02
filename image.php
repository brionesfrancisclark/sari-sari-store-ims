<?php

declare(strict_types=1);

/*
 * A product photo kept in the database (the cloud website: see ProductImages). Like the files in
 * uploads/products, a photo is reached only by its random 32-character name, is sent only as an
 * image, and may be kept by the browser for a year (a changed photo always gets a new name).
 */

define('APP_STATELESS', true);
require __DIR__ . '/app/bootstrap.php';

use App\Core\Database;
use App\Services\ProductImages;

$name = (string) ($_GET['f'] ?? '');
$type = ProductImages::contentType($name);
$photo = null;
if (preg_match(ProductImages::NAME, $name) === 1 && $type !== null) {
    try {
        $photo = Database::row('SELECT data, sha256 FROM product_images WHERE name = ?', [$name]);
    } catch (PDOException $e) {
        error_log('Product photo could not be read: ' . $e->getMessage());   // e.g. the table is not there yet
    }
}

header_remove('Cache-Control');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; sandbox");
if ($photo === null) {
    http_response_code(404);
    header('Cache-Control: no-store');
    exit;
}
$etag = '"' . $photo['sha256'] . '"';
header('Cache-Control: public, max-age=31536000, immutable');
header('ETag: ' . $etag);
if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
    http_response_code(304);
    exit;
}
header('Content-Type: ' . $type);
header('Content-Length: ' . strlen((string) $photo['data']));
echo $photo['data'];
