<?php

declare(strict_types=1);

/*
 * Runs each time the cloud website starts (deploy/docker-entrypoint.sh): creates the store's
 * tables in the cloud database if it has none yet, or applies the database updates a new version
 * of the system brings. Existing data is never deleted or changed. Default categories are added
 * only for a brand-new store (SARISARI_ALLOW_SETUP=1): data brought over with
 * tools/cloud-migrate.php has its own.
 *
 * Never stops the website from starting: a problem is written to the web host's log, and the
 * pages say that the database cannot be reached.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('APP_STATELESS', true);
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Schema;

$db = config('db');
if ((string) $db['host'] === '' || (string) $db['user'] === '') {
    fwrite(STDERR, "cloud-schema: SARISARI_DB_HOST and SARISARI_DB_USER are not set: skipping the database check.\n");
    exit(0);
}
if (preg_match('/^[A-Za-z0-9_]+$/', (string) $db['name']) !== 1) {
    fwrite(STDERR, "cloud-schema: SARISARI_DB_NAME may only use letters, numbers and underscores.\n");
    exit(0);
}

for ($try = 1; ; $try++) {
    try {
        $pdo = Database::connect(['name' => 'information_schema'] + $db);
        try {
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$db['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        } catch (PDOException) {
            // The website's own database user may work only inside its database (docs/CLOUD_DEPLOYMENT.md, step 3).
        }
        $pdo->exec("USE `{$db['name']}`");
        foreach (Schema::install($pdo, seed: (bool) config('app.allow_web_setup', false)) as $line) {
            echo "cloud-schema: {$line}\n";
        }
        exit(0);
    } catch (Throwable $e) {
        $message = $e->getPrevious() !== null ? $e->getPrevious()->getMessage() : $e->getMessage();
        fwrite(STDERR, "cloud-schema: attempt {$try} failed: {$message}\n");
        if ($try >= 3) {
            exit(0);
        }
        sleep(5);
    }
}
