<?php

declare(strict_types=1);

/*
 * One-time data import for the cloud website: how the store's records reach the cloud database when
 * they are copied by tools/cloud-import-client.php instead of tools/cloud-migrate.php.
 *
 * Closed (404) unless the web host has the environment variable SARISARI_IMPORT_TOKEN (at least 32
 * characters), and every request must carry that token in the X-Import-Token header. The token is
 * set only while the data is being brought over, then removed. Records are only ever added to EMPTY
 * tables (nothing is doubled), with table and column names checked against the database itself, and
 * every value sent as a bound value. JSON in, JSON out.
 *
 * Actions (POST, JSON body {"action": ...}):
 *   status   record counts of the data tables
 *   rows     {table, columns, binary, rows}: add records (binary columns base64-encoded)
 *   next     {next: {table: n}}: the next record numbers
 *   reset    empty every data table (to start a failed import again)
 *   verify   {columns: {table: [...]}}: record count and SHA-256 checksum of every table and the photos
 */

define('APP_STATELESS', true);
require __DIR__ . '/app/bootstrap.php';

use App\Core\Database;
use App\Services\DataTransfer;

header_remove('Set-Cookie');
$token = (string) getenv('SARISARI_IMPORT_TOKEN');
$given = (string) ($_SERVER['HTTP_X_IMPORT_TOKEN'] ?? '');
if (strlen($token) < 32 || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !hash_equals($token, $given)) {
    http_response_code(404);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
$reply = static function (array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

$request = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($request)) {
    $reply(['error' => 'The request is not JSON.'], 400);
}

try {
    $pdo = Database::pdo();
    $dataTables = DataTransfer::dataTables($pdo);
    $importable = array_merge($dataTables, ['product_images']);
    $counts = static function () use ($pdo, $importable): array {
        $counts = [];
        foreach ($importable as $table) {
            $counts[$table] = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        }
        return $counts;
    };

    switch ($request['action'] ?? '') {
        case 'status':
            $reply(['tables' => $counts(), 'tidb' => App\Core\Schema::isTiDB($pdo),
                'version' => $pdo->query('SELECT MAX(version) FROM schema_migrations')->fetchColumn()]);

        case 'rows':
            $table = (string) ($request['table'] ?? '');
            if (!in_array($table, $importable, true)) {
                $reply(['error' => "Not a data table: {$table}"], 400);
            }
            $columns = array_values((array) ($request['columns'] ?? []));
            $binary = array_values((array) ($request['binary'] ?? []));
            $rows = (array) ($request['rows'] ?? []);
            if (!empty($request['first']) && (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn() > 0) {
                $reply(['error' => "The cloud table {$table} already has records: nothing was added."], 409);
            }
            $binaryAt = array_keys(array_filter($columns, static fn ($c): bool => in_array($c, $binary, true)));
            foreach ($rows as &$row) {
                foreach ($binaryAt as $i) {
                    if (isset($row[$i])) {
                        $row[$i] = base64_decode((string) $row[$i], true);
                    }
                }
            }
            unset($row);
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            $added = Database::transaction(static fn (): int => DataTransfer::insert($pdo, $table, $columns, $rows));
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            $reply(['added' => $added]);

        case 'next':
            $reply(['problems' => DataTransfer::setNextNumbers($pdo, array_intersect_key((array) ($request['next'] ?? []), array_flip($dataTables)))]);

        case 'reset':
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach (array_merge($importable, ['sessions']) as $table) {
                $pdo->exec("DELETE FROM `{$table}`");
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            $reply(['tables' => $counts()]);

        case 'verify':
            $result = [];
            foreach ((array) ($request['columns'] ?? []) as $table => $columns) {
                if (!in_array($table, $importable, true)) {
                    continue;
                }
                $known = DataTransfer::columns($pdo, (string) $table);
                $columns = array_values(array_intersect((array) $columns, $known));
                [$count, $sum] = DataTransfer::checksum($pdo, (string) $table, $columns);
                $result[$table] = ['count' => $count, 'checksum' => $sum];
            }
            $admins = $pdo->query('SELECT COUNT(*) FROM admin')->fetchColumn();
            $failed = array_keys(array_filter(App\Services\ReportService::consistencyChecks(), static fn (bool $ok): bool => !$ok));
            $reply(['tables' => $result, 'admins' => (int) $admins, 'failed_checks' => $failed]);
    }
    $reply(['error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
    error_log('cloud-import: ' . $e);
    $reply(['error' => $e->getMessage()], 500);
}
