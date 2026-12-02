<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use SessionHandlerInterface;
use SessionUpdateTimestampHandlerInterface;
use Throwable;

/**
 * Logins kept in the database (table sessions) instead of files: used on the cloud website, whose
 * web server keeps no files between restarts (storage.sessions = 'database' in app/config.php).
 *
 * Works like PHP's own file sessions: while a page runs, its login record is locked (SELECT ... FOR
 * UPDATE), so two pages of the same login opened at once wait for each other instead of one
 * undoing the other's changes (e.g. a used "save once" form token). The lock is held on a second
 * connection of its own, so it never mixes with the page's own database work.
 * Only an unknown or expired session id is refused (strict mode): PHP then makes a new one.
 */
final class DatabaseSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    private ?PDO $pdo = null;
    private bool $locked = false;

    public static function register(): void
    {
        session_set_save_handler(new self(), true);
    }

    private function pdo(): PDO
    {
        return $this->pdo ??= Database::connect();
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $pdo = $this->pdo();
        if (!$this->locked) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
            $this->locked = true;
        }
        $statement = $pdo->prepare('SELECT data FROM sessions WHERE id = ? AND expires_at >= ? FOR UPDATE');
        $statement->execute([$id, time()]);
        $data = $statement->fetchColumn();
        return $data === false ? '' : (string) $data;
    }

    public function write(string $id, string $data): bool
    {
        $pdo = $this->pdo();
        $statement = $pdo->prepare('INSERT INTO sessions (id, data, expires_at) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE data = VALUES(data), expires_at = VALUES(expires_at)');
        $statement->bindValue(1, $id);
        $statement->bindValue(2, $data, PDO::PARAM_LOB);
        $statement->bindValue(3, time() + $this->lifetime(), PDO::PARAM_INT);
        $statement->execute();
        $this->commit();
        return true;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        $this->pdo()->prepare('UPDATE sessions SET expires_at = ? WHERE id = ?')->execute([time() + $this->lifetime(), $id]);
        $this->commit();
        return true;
    }

    public function validateId(string $id): bool
    {
        $statement = $this->pdo()->prepare('SELECT 1 FROM sessions WHERE id = ? AND expires_at >= ?');
        $statement->execute([$id, time()]);
        return $statement->fetchColumn() !== false;
    }

    public function destroy(string $id): bool
    {
        $this->pdo()->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
        return true;
    }

    public function close(): bool
    {
        $this->commit();
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        try {
            $statement = $this->pdo()->prepare('DELETE FROM sessions WHERE expires_at < ? LIMIT 1000');
            $statement->execute([time()]);
            return $statement->rowCount();
        } catch (Throwable $e) {
            error_log('Session cleanup failed: ' . $e->getMessage());
            return 0;
        }
    }

    private function commit(): void
    {
        if ($this->locked && $this->pdo !== null && $this->pdo->inTransaction()) {
            $this->pdo->commit();
        }
        $this->locked = false;
    }

    private function lifetime(): int
    {
        return max(600, (int) ini_get('session.gc_maxlifetime'));
    }
}
