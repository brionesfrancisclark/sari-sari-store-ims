<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

/**
 * Moving the store's records between two databases with the same tables (the store computer and
 * the cloud database), and checking that they arrived unchanged. Used by tools/cloud-migrate.php,
 * cloud-import.php and tools/cloud-import-client.php.
 *
 * Table and column names are only ever taken from the database's own list of its tables
 * (information_schema), never from the request, so they cannot carry SQL.
 */
final class DataTransfer
{
    /**
     * Not store data: logins, the record of database updates and the website's own settings (each
     * database keeps its own). product_images is moved and checked separately, with the photo files.
     */
    public const SKIP_TABLES = ['sessions', 'schema_migrations', 'app_settings', 'product_images'];

    /** @return list<string> */
    public static function tables(PDO $pdo): array
    {
        return $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    /** The store's data tables (everything but SKIP_TABLES). @return list<string> */
    public static function dataTables(PDO $pdo): array
    {
        return array_values(array_filter(self::tables($pdo), static fn (string $t): bool => !in_array($t, self::SKIP_TABLES, true)));
    }

    /** @return list<string> in name order */
    public static function columns(PDO $pdo, string $table): array
    {
        $statement = $pdo->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY column_name');
        $statement->execute([$table]);
        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<string> the columns holding binary data */
    public static function binaryColumns(PDO $pdo, string $table): array
    {
        $statement = $pdo->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?
            AND data_type IN ('blob', 'tinyblob', 'mediumblob', 'longblob', 'binary', 'varbinary') ORDER BY column_name");
        $statement->execute([$table]);
        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<string> the primary key's columns */
    public static function keyColumns(PDO $pdo, string $table): array
    {
        $statement = $pdo->prepare("SELECT column_name FROM information_schema.key_column_usage
            WHERE table_schema = DATABASE() AND table_name = ? AND constraint_name = 'PRIMARY' ORDER BY ordinal_position");
        $statement->execute([$table]);
        return $statement->fetchAll(PDO::FETCH_COLUMN);
    }

    /** All records of a table in primary-key order, columns in name order. @return iterable<list<mixed>> */
    public static function rows(PDO $pdo, string $table, ?array $columns = null): iterable
    {
        $columns ??= self::columns($pdo, $table);
        $keys = self::keyColumns($pdo, $table) ?: $columns;
        return $pdo->query('SELECT `' . implode('`, `', $columns) . "` FROM `{$table}` ORDER BY `" . implode('`, `', $keys) . '`', PDO::FETCH_NUM);
    }

    /**
     * Inserts records into $table with their own record numbers. $columns must all be columns of the
     * table (checked against the database). Returns how many were inserted.
     *
     * @param list<string> $columns
     * @param list<list<mixed>> $rows
     */
    public static function insert(PDO $pdo, string $table, array $columns, array $rows): int
    {
        if (!in_array($table, self::tables($pdo), true)) {
            throw new RuntimeException("Unknown table: {$table}");
        }
        $known = self::columns($pdo, $table);
        foreach ($columns as $column) {
            if (!is_string($column) || !in_array($column, $known, true)) {
                throw new RuntimeException("The table {$table} has no column " . (is_string($column) ? $column : '?'));
            }
        }
        $list = '`' . implode('`, `', $columns) . '`';
        $placeholders = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $inserted = 0;
        foreach (array_chunk($rows, 100) as $chunk) {
            $statement = $pdo->prepare("INSERT INTO `{$table}` ({$list}) VALUES " . implode(', ', array_fill(0, count($chunk), $placeholders)));
            $i = 1;
            foreach ($chunk as $values) {
                if (!is_array($values) || count($values) !== count($columns)) {
                    throw new RuntimeException("A record for {$table} has the wrong number of values.");
                }
                foreach (array_values($values) as $value) {
                    $statement->bindValue($i++, $value, match (true) {
                        $value === null => PDO::PARAM_NULL,
                        is_int($value) => PDO::PARAM_INT,
                        is_bool($value) => PDO::PARAM_INT,
                        default => PDO::PARAM_STR,
                    });
                }
            }
            $statement->execute();
            $inserted += count($chunk);
        }
        return $inserted;
    }

    /**
     * Record count and SHA-256 checksum of every value, in primary-key order. Two databases with the
     * same records give the same checksum. $columns: the columns to compare (default: all).
     *
     * @return array{int, string}
     */
    public static function checksum(PDO $pdo, string $table, ?array $columns = null): array
    {
        $hash = hash_init('sha256');
        $count = 0;
        foreach (self::rows($pdo, $table, $columns) as $row) {
            foreach ($row as $value) {
                hash_update($hash, $value === null ? 'N;' : 'S' . strlen((string) $value) . ':' . $value . ';');
            }
            hash_update($hash, "\n");
            $count++;
        }
        return [$count, hash_final($hash)];
    }

    /** The next record number of each table that has one (AUTO_INCREMENT). @return array<string, int> */
    public static function nextNumbers(PDO $pdo, array $tables): array
    {
        $next = [];
        foreach ($tables as $table) {
            $value = $pdo->query('SHOW TABLE STATUS LIKE ' . $pdo->quote($table))->fetch()['Auto_increment'] ?? null;
            if ($value !== null) {
                $next[$table] = (int) $value;
            }
        }
        return $next;
    }

    /** Sets the next record numbers (numbers of deleted records are not reused). Returns problems. @return list<string> */
    public static function setNextNumbers(PDO $pdo, array $next): array
    {
        $problems = [];
        $tables = self::tables($pdo);
        foreach ($next as $table => $value) {
            if (!in_array($table, $tables, true)) {
                continue;
            }
            try {
                $pdo->exec("ALTER TABLE `{$table}` AUTO_INCREMENT = " . (int) $value);
            } catch (\Throwable $e) {
                $problems[] = "{$table}: " . $e->getMessage();
            }
        }
        return $problems;
    }
}
