<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AlreadySaved;
use App\Core\Database;
use App\Core\Money;
use DomainException;
use PDOException;

/**
 * Operating expenses (rent, electricity, wages...). They are what turns gross profit into net
 * profit. A mistaken expense is voided, never deleted.
 */
final class ExpenseService
{
    public const PER_PAGE = 25;
    /** Suggested categories. Any other short word can be typed too. */
    public const CATEGORIES = ['Rent', 'Electricity', 'Water', 'Wages', 'Transportation', 'Supplies', 'Repairs', 'Permits and fees', 'Internet and load', 'Other'];

    /**
     * Records an expense and returns its id.
     *
     * @param array{spent_on: string, category: string, description: string, amount: int} $data validated values
     * @throws AlreadySaved when this same form was already saved
     */
    public static function create(array $data, string $formToken): int
    {
        if ($data['amount'] <= 0) {
            throw new DomainException('Enter the amount spent.');
        }
        try {
            Database::run(
                'INSERT INTO expenses (spent_on, category, description, amount, form_token)
                 VALUES (:spent_on, :category, :description, :amount, :token)',
                [
                    'spent_on' => $data['spent_on'],
                    'category' => $data['category'],
                    'description' => $data['description'] === '' ? null : $data['description'],
                    'amount' => Money::toDecimal($data['amount']),
                    'token' => $formToken,
                ]
            );
        } catch (PDOException $e) {
            if (Database::duplicateKey($e) === 'uq_expenses_form_token') {
                throw new AlreadySaved((int) Database::value('SELECT id FROM expenses WHERE form_token = :token', ['token' => $formToken]));
            }
            throw $e;
        }
        return (int) Database::pdo()->lastInsertId();
    }

    public static function void(int $id, string $reason): void
    {
        Database::transaction(static function () use ($id, $reason): void {
            $status = Database::value('SELECT status FROM expenses WHERE id = :id FOR UPDATE', ['id' => $id]);
            if ($status === null) {
                throw new DomainException('That expense no longer exists.');
            }
            if ($status !== 'recorded') {
                throw new DomainException('This expense was already voided.');
            }
            Database::run(
                "UPDATE expenses SET status = 'voided', voided_at = NOW(), void_reason = :reason WHERE id = :id",
                ['reason' => $reason, 'id' => $id]
            );
        });
    }

    /**
     * Expenses matching the filters, newest first.
     *
     * @param array{q?: string, from?: ?string, to?: ?string, status?: string} $filters
     * @return array{rows: list<array>, total: int, sum: int} sum: the recorded expenses matching (centavos)
     */
    public static function search(array $filters, int $page): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (in_array($filters['status'] ?? 'all', ['recorded', 'voided'], true)) {
            $where[] = 'status = :status';
            $params['status'] = $filters['status'];
        }
        if (($filters['from'] ?? null) !== null) {
            $where[] = 'spent_on >= :from';
            $params['from'] = $filters['from'];
        }
        if (($filters['to'] ?? null) !== null) {
            $where[] = 'spent_on <= :to';
            $params['to'] = $filters['to'];
        }
        $q = trim($filters['q'] ?? '');
        if ($q !== '') {
            $where[] = '(category LIKE :category OR description LIKE :description)';
            $params['category'] = $params['description'] = '%' . addcslashes($q, '%_\\') . '%';
        }
        $whereSql = implode(' AND ', $where);
        $total = (int) Database::value("SELECT COUNT(*) FROM expenses WHERE {$whereSql}", $params);
        $sum = Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE {$whereSql} AND status = 'recorded'",
            $params
        ));
        $rows = Database::rows(
            "SELECT * FROM expenses WHERE {$whereSql} ORDER BY spent_on DESC, id DESC LIMIT :limit OFFSET :offset",
            $params + ['limit' => self::PER_PAGE, 'offset' => ($page - 1) * self::PER_PAGE]
        );
        return ['rows' => $rows, 'total' => $total, 'sum' => $sum];
    }

    /** Recorded expenses per category in a period, largest first. */
    public static function byCategory(string $from, string $to): array
    {
        return array_map(static fn (array $row): array => ['category' => $row['category'], 'total' => Money::fromDecimal((string) $row['total'])],
            Database::rows(
                "SELECT category, SUM(amount) AS total FROM expenses
                  WHERE status = 'recorded' AND spent_on BETWEEN :from AND :to
                  GROUP BY category ORDER BY total DESC, category",
                ['from' => $from, 'to' => $to]
            ));
    }

    /** Categories for the suggestions: the usual ones plus any typed before. */
    public static function categories(): array
    {
        $used = array_column(Database::rows('SELECT DISTINCT category FROM expenses ORDER BY category'), 'category');
        return array_values(array_unique(array_merge(self::CATEGORIES, $used)));
    }
}
