<?php

declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * The shared database connection, with safe settings, plus short query helpers.
 * Every query is a prepared statement: values are never pasted into the SQL.
 */
final class Database
{
    private const SQL_MODE = 'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ZERO_DATE,'
        . 'NO_ZERO_IN_DATE,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY';

    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        return self::$pdo ??= self::connect();
    }

    /** Closes the connection; the next query opens a new one (e.g. after tools/restore.php reloaded the database). */
    public static function disconnect(): void
    {
        self::$pdo = null;
    }

    /** Run a statement with its values. Integers are sent as numbers, everything else as text. */
    public static function run(string $sql, array $params = []): PDOStatement
    {
        $statement = self::pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $statement->bindValue(
                is_int($key) ? $key + 1 : ':' . ltrim($key, ':'),
                is_bool($value) ? (int) $value : $value,
                match (true) {
                    is_int($value), is_bool($value) => PDO::PARAM_INT,
                    $value === null => PDO::PARAM_NULL,
                    default => PDO::PARAM_STR,
                },
            );
        }
        $statement->execute();
        return $statement;
    }

    /** The first row, or null when there is none. */
    public static function row(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** All rows. */
    public static function rows(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** The first column of the first row, or null when there is no row. */
    public static function value(string $sql, array $params = []): mixed
    {
        $value = self::run($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /**
     * Run $work as one transaction: everything is saved, or on any error nothing is.
     *
     * $readCommitted: every plain read inside sees what other saves have committed up to that
     * moment, instead of a snapshot taken at the transaction's first read. Needed when the work
     * locks a record (FOR UPDATE) and then reads other records that a save on another device may
     * have just committed while it waited for the lock.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function transaction(callable $work, bool $readCommitted = false): mixed
    {
        $pdo = self::pdo();
        if ($readCommitted) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');   // applies to the next transaction only
        }
        $pdo->beginTransaction();
        try {
            $result = $work();
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Stops with an error unless called inside Database::transaction(), for work that must be all-or-nothing. */
    public static function requireTransaction(): void
    {
        if (!self::pdo()->inTransaction()) {
            throw new LogicException('This must run inside Database::transaction().');
        }
    }

    /** The UNIQUE key a failed insert or update collided with (e.g. 'uq_products_name'), or null. */
    public static function duplicateKey(Throwable $e): ?string
    {
        if ($e instanceof PDOException && ($e->errorInfo[1] ?? null) === 1062
            && preg_match("/for key '(?:[^'.]*\\.)?([^']+)'/", $e->getMessage(), $m) === 1) {
            return $m[1];
        }
        return null;
    }

    /**
     * Uses $pdo as the shared connection (null: back to the one from app/config.php). For
     * tools/cloud-migrate.php, which runs the record checks on the cloud database.
     */
    public static function setConnection(?PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    /**
     * Opens a new connection with the same safe settings. $db: host, port, name, user, password and
     * optionally ssl_ca (encrypted connection, server certificate checked: the cloud database).
     * Defaults to the database in app/config.php.
     */
    public static function connect(?array $db = null): PDO
    {
        $db ??= config('db');
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['name']);
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];
        if ((string) ($db['ssl_ca'] ?? '') !== '') {
            $options[PDO::MYSQL_ATTR_SSL_CA] = (string) $db['ssl_ca'];
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }
        try {
            $pdo = new PDO($dsn, $db['user'], $db['password'], $options);
        } catch (PDOException $e) {
            throw DatabaseUnavailable::from($e);
        }

        // Same clock as PHP (Asia/Manila), and strict mode so bad data is refused instead of
        // silently changed. XAMPP's MariaDB is not strict by default.
        $offset = (new DateTimeImmutable())->format('P');
        $pdo->exec("SET time_zone = '{$offset}', sql_mode = '" . self::SQL_MODE . "'");

        return $pdo;
    }
}
