<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use finfo;
use RuntimeException;

/**
 * Product images: an uploaded file stored in uploads/products, or a web link.
 *
 * Uploads are checked by their actual content (never by file name or the type the browser
 * claims), limited to JPEG, PNG, GIF and WebP up to 5 MB, and saved under a random name.
 * uploads/.htaccess serves only such image files and lets nothing in that folder run as code.
 */
final class ProductImages
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const ACCEPT = 'image/jpeg,image/png,image/gif,image/webp';

    private const FOLDER = 'uploads/products';
    private const MAX_SIDE = 12000;
    /** Image type => [content type, file extension] */
    private const TYPES = [
        IMAGETYPE_JPEG => ['image/jpeg', 'jpg'],
        IMAGETYPE_PNG => ['image/png', 'png'],
        IMAGETYPE_GIF => ['image/gif', 'gif'],
        IMAGETYPE_WEBP => ['image/webp', 'webp'],
    ];

    /**
     * Checks an uploaded file from $_FILES and stores it. Returns its path inside the app folder.
     *
     * @throws DomainException with a message for the form when the file is not acceptable
     */
    public static function storeUpload(array $file): string
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($error === UPLOAD_ERR_NO_FILE) {
            throw new DomainException('Choose an image file to upload.');
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || (int) ($file['size'] ?? 0) > self::MAX_BYTES) {
            throw new DomainException('The image is larger than 5 MB. Choose a smaller one.');
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
            throw new DomainException('The upload did not finish. Please try again.');
        }

        $contentType = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $info = @getimagesize($tmp);
        $type = is_array($info) ? $info[2] : null;
        if ($type === null || !isset(self::TYPES[$type]) || self::TYPES[$type][0] !== $contentType) {
            throw new DomainException('Only JPG, PNG, GIF or WebP images can be uploaded.');
        }
        if ($info[0] < 1 || $info[1] < 1 || $info[0] > self::MAX_SIDE || $info[1] > self::MAX_SIDE) {
            throw new DomainException('The image dimensions are too large. Choose a smaller image.');
        }

        $folder = APP_ROOT . '/' . self::FOLDER;
        if (!is_dir($folder)) {
            mkdir($folder, 0775, true);
        }
        $name = bin2hex(random_bytes(16)) . '.' . self::TYPES[$type][1];
        if (!move_uploaded_file($tmp, $folder . '/' . $name)) {
            throw new RuntimeException('Could not save the uploaded image.');
        }
        return self::FOLDER . '/' . $name;
    }

    /** Removes an uploaded image file. Ignores anything that is not one of our stored images. */
    public static function delete(?string $path): void
    {
        if ($path === null || preg_match('#^uploads/products/[0-9a-f]{32}\.(jpg|png|gif|webp)$#', $path) !== 1) {
            return;
        }
        $file = APP_ROOT . '/' . $path;
        if (is_file($file)) {
            unlink($file);
        }
    }

    /** The address of a product's image, or of the placeholder when it has none. */
    public static function src(array $product): string
    {
        if (!empty($product['image_path'])) {
            return url($product['image_path']);
        }
        if (!empty($product['image_url'])) {
            return $product['image_url'];
        }
        return self::placeholder();
    }

    public static function placeholder(): string
    {
        return asset('img/no-image.svg');
    }
}
