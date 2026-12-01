<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AlreadySaved;
use App\Core\Database;
use App\Core\Money;
use DomainException;
use PDOException;

/**
 * Payments customers make on their utang. A payment is split across one or more of the customer's
 * utang (allocations). It can never be more than the customer owes, and each part can never be
 * more than what is left on that utang.
 *
 * Each part also records the purchase cost it recovers, so cost of goods sold follows the money:
 *   cost portion = part × utang cost ÷ utang total, rounded to the centavo,
 *   except that the part which clears an utang takes all of that utang's cost not yet recovered,
 *   so a fully paid utang's portions add up to its cost exactly.
 * After a return on the utang (ReturnService), the cost still to recover is the cost of what the
 * customer kept, less what was recovered so far, and each part takes its share of that:
 *   cost portion = part × cost still to recover ÷ what the utang still owes.
 */
final class PaymentService
{
    public const PER_PAGE = 25;
    public const STATUSES = ['all' => 'All payments', 'recorded' => 'Recorded', 'voided' => 'Voided'];

    /**
     * Records a payment and returns its id.
     *
     * @param array<int, int>|null $split utang id => amount (centavos). Null or empty: oldest utang first.
     * @throws AlreadySaved when this same payment form was already saved
     * @throws DomainException when the payment does not fit what is owed
     */
    public static function create(int $customerId, int $amount, ?array $split, string $notes, string $formToken): int
    {
        if ($amount <= 0) {
            throw new DomainException('Enter the amount received.');
        }
        try {
            return Database::transaction(static function () use ($customerId, $amount, $split, $notes, $formToken): int {
                CustomerService::lock($customerId);
                // The same form sent again (double-click, refresh): it was saved, so do not check or save it again.
                $saved = Database::value('SELECT id FROM customer_payments WHERE form_token = :token', ['token' => $formToken]);
                if ($saved !== null) {
                    throw new AlreadySaved((int) $saved);
                }
                $balance = CustomerService::balance($customerId);
                if ($balance <= 0) {
                    throw new DomainException('This customer has no balance to pay.');
                }
                if ($amount > $balance) {
                    throw new DomainException('The payment (' . Money::format($amount) . ') is more than the balance ('
                        . Money::format($balance) . '). Record at most ' . Money::format($balance) . '.');
                }

                $open = self::openUtang($customerId, true);
                $byId = array_column($open, null, 'id');
                $parts = $split === null || $split === [] ? self::oldestFirst($open, $amount) : array_filter($split, static fn (int $a): bool => $a > 0);
                if ($parts === []) {
                    throw new DomainException('Choose which utang the payment is for.');
                }
                foreach ($parts as $saleId => $part) {
                    if (!isset($byId[$saleId])) {
                        throw new DomainException('Utang ' . sale_number((int) $saleId, 'credit') . ' is not an unpaid utang of this customer.');
                    }
                    if ($part > $byId[$saleId]['remaining']) {
                        throw new DomainException('Only ' . Money::format($byId[$saleId]['remaining']) . ' is left on utang '
                            . sale_number((int) $saleId, 'credit') . '.');
                    }
                }
                if (array_sum($parts) !== $amount) {
                    throw new DomainException('The parts (' . Money::format(array_sum($parts)) . ') must add up to the payment ('
                        . Money::format($amount) . ').');
                }

                Database::run(
                    'INSERT INTO customer_payments (customer_id, amount, balance_before, notes, form_token)
                     VALUES (:customer, :amount, :before, :notes, :token)',
                    [
                        'customer' => $customerId,
                        'amount' => Money::toDecimal($amount),
                        'before' => Money::toDecimal($balance),
                        'notes' => $notes === '' ? null : $notes,
                        'token' => $formToken,
                    ]
                );
                $paymentId = (int) Database::pdo()->lastInsertId();

                foreach ($parts as $saleId => $part) {
                    $sale = $byId[$saleId];
                    $left = $sale['remaining'] - $part;
                    $cost = Money::fromDecimal($sale['total_cost']);
                    $recovered = self::recoveredCost($saleId);
                    $returns = ReturnService::totals($saleId);
                    if ($returns['count'] === 0) {
                        $portion = $left === 0
                            ? $cost - $recovered
                            : min($cost - $recovered, Money::mulDiv($part, $cost, Money::fromDecimal($sale['total_amount'])));
                    } else {
                        $costLeft = max(0, $cost - $returns['cost'] - $recovered);
                        $portion = $left === 0 ? $costLeft : min($costLeft, Money::mulDiv($part, $costLeft, $sale['remaining']));
                    }
                    Database::run(
                        'INSERT INTO payment_allocations (payment_id, sale_id, amount, cost_portion, balance_after)
                         VALUES (:payment, :sale, :amount, :cost, :after)',
                        [
                            'payment' => $paymentId,
                            'sale' => $saleId,
                            'amount' => Money::toDecimal($part),
                            'cost' => Money::toDecimal(max(0, $portion)),
                            'after' => Money::toDecimal($left),
                        ]
                    );
                }
                return $paymentId;
            });
        } catch (PDOException $e) {
            if (Database::duplicateKey($e) === 'uq_customer_payments_form_token') {
                throw new AlreadySaved((int) Database::value('SELECT id FROM customer_payments WHERE form_token = :token', ['token' => $formToken]));
            }
            throw $e;
        }
    }

    /**
     * Voids a payment entered by mistake. It stays on record, marked voided, and the utang it was
     * applied to owe that money again.
     */
    public static function void(int $id, string $reason): void
    {
        // Read committed: a return saved a moment earlier on another device is seen by the check below.
        Database::transaction(static function () use ($id, $reason): void {
            $payment = Database::row('SELECT customer_id FROM customer_payments WHERE id = :id', ['id' => $id]);
            if ($payment === null) {
                throw new DomainException('That payment no longer exists.');
            }
            CustomerService::lock((int) $payment['customer_id']);
            $status = Database::value('SELECT status FROM customer_payments WHERE id = :id FOR UPDATE', ['id' => $id]);
            if ($status !== 'recorded') {
                throw new DomainException('This payment was already voided.');
            }
            // A return made after this payment worked out its credit and refund from what was paid
            // then, so taking the payment back would leave that return wrong.
            $laterReturn = Database::value(
                'SELECT MIN(r.id) FROM sale_returns r
                   JOIN payment_allocations a ON a.sale_id = r.sale_id AND a.payment_id = :payment
                   JOIN customer_payments p ON p.id = a.payment_id
                  WHERE r.created_at >= p.created_at',
                ['payment' => $id]
            );
            if ($laterReturn !== null) {
                throw new DomainException('Items were returned (' . return_number((int) $laterReturn) . ') from an utang this payment paid, '
                    . 'after the payment was made, so the payment can no longer be voided.');
            }
            Database::run(
                "UPDATE customer_payments SET status = 'voided', voided_at = NOW(), void_reason = :reason WHERE id = :id",
                ['reason' => $reason, 'id' => $id]
            );
        }, readCommitted: true);
    }

    /**
     * The customer's utang that still have a balance, oldest first (the order payments fill them).
     * $lock: lock those utang rows too (inside a transaction).
     *
     * @return list<array> rows of sales with paid, remaining and payment_status
     */
    public static function openUtang(int $customerId, bool $lock = false): array
    {
        $rows = Database::rows(
            "SELECT s.*, " . CustomerService::PAID_SQL . "
               FROM sales s
              WHERE s.customer_id = :id AND s.type = 'credit' AND s.status = 'completed'
              ORDER BY s.created_at, s.id" . ($lock ? ' FOR UPDATE' : ''),
            ['id' => $customerId]
        );
        $open = [];
        foreach ($rows as $row) {
            $row = CustomerService::withUtangStatus($row);
            if ($row['remaining'] > 0) {
                $row['id'] = (int) $row['id'];
                $open[] = $row;
            }
        }
        return $open;
    }

    /**
     * Splits an amount over open utang, oldest first.
     *
     * @param list<array{id: int, remaining: int}> $open
     * @return array<int, int> utang id => amount
     */
    public static function oldestFirst(array $open, int $amount): array
    {
        $parts = [];
        foreach ($open as $sale) {
            if ($amount <= 0) {
                break;
            }
            $part = min($amount, $sale['remaining']);
            $parts[$sale['id']] = $part;
            $amount -= $part;
        }
        return $parts;
    }

    /**
     * The cost of utang $saleId recovered so far (centavos): the cost portions of its payments that
     * are not voided, less the cost its returns took back (cost_reversed).
     */
    public static function recoveredCost(int $saleId): int
    {
        $portions = Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(a.cost_portion), 0) FROM payment_allocations a
               JOIN customer_payments p ON p.id = a.payment_id AND p.status = 'recorded'
              WHERE a.sale_id = :sale",
            ['sale' => $saleId]
        ));
        $reversed = Money::fromDecimal((string) Database::value(
            'SELECT COALESCE(SUM(cost_reversed), 0) FROM sale_returns WHERE sale_id = :sale',
            ['sale' => $saleId]
        ));
        return $portions - $reversed;
    }

    /** A payment with its customer's name, or null. */
    public static function find(int $id): ?array
    {
        return Database::row(
            'SELECT p.*, c.name AS customer_name, c.phone AS customer_phone
               FROM customer_payments p JOIN customers c ON c.id = p.customer_id
              WHERE p.id = :id',
            ['id' => $id]
        );
    }

    /** How a payment was split: each utang, its date and total, the part applied and what it still owed after. */
    public static function allocations(int $paymentId): array
    {
        return Database::rows(
            'SELECT a.*, s.created_at AS sale_created_at, s.total_amount AS sale_total, s.status AS sale_status
               FROM payment_allocations a JOIN sales s ON s.id = a.sale_id
              WHERE a.payment_id = :id
              ORDER BY s.created_at, s.id',
            ['id' => $paymentId]
        );
    }

    /** The payments applied to one utang, oldest first (voided ones too, marked by p_status). */
    public static function forUtang(int $saleId): array
    {
        return Database::rows(
            'SELECT a.*, p.created_at AS paid_at, p.status AS p_status
               FROM payment_allocations a JOIN customer_payments p ON p.id = a.payment_id
              WHERE a.sale_id = :id
              ORDER BY p.created_at, p.id',
            ['id' => $saleId]
        );
    }

    /**
     * Payments matching the filters, newest first.
     *
     * @param array{q?: string, status?: string, from?: ?string, to?: ?string} $filters
     * @return array{rows: list<array>, total: int, sum: int} sum: total of the recorded payments matching
     */
    public static function search(array $filters, int $page): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (in_array($filters['status'] ?? 'all', ['recorded', 'voided'], true)) {
            $where[] = 'p.status = :status';
            $params['status'] = $filters['status'];
        }
        if (($filters['from'] ?? null) !== null) {
            $where[] = 'p.created_at >= :from';
            $params['from'] = $filters['from'] . ' 00:00:00';
        }
        if (($filters['to'] ?? null) !== null) {
            $where[] = 'p.created_at < :to + INTERVAL 1 DAY';
            $params['to'] = $filters['to'] . ' 00:00:00';
        }
        $q = trim($filters['q'] ?? '');
        if ($q !== '') {
            $text = '(c.name LIKE :name OR p.notes LIKE :notes)';
            $params['name'] = $params['notes'] = '%' . addcslashes($q, '%_\\') . '%';
            if (preg_match('/^(?:p-?|#)?0*(\d{1,10})$/i', $q, $m) === 1) {
                $text = "(p.id = :id OR {$text})";
                $params['id'] = (int) $m[1];
            }
            $where[] = $text;
        }
        $whereSql = implode(' AND ', $where);
        $from = 'customer_payments p JOIN customers c ON c.id = p.customer_id';
        $total = (int) Database::value("SELECT COUNT(*) FROM {$from} WHERE {$whereSql}", $params);
        $sum = Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(p.amount), 0) FROM {$from} WHERE {$whereSql} AND p.status = 'recorded'",
            $params
        ));
        $rows = Database::rows(
            "SELECT p.*, c.name AS customer_name,
                    (SELECT COUNT(*) FROM payment_allocations a WHERE a.payment_id = p.id) AS parts
               FROM {$from} WHERE {$whereSql}
              ORDER BY p.created_at DESC, p.id DESC
              LIMIT :limit OFFSET :offset",
            $params + ['limit' => self::PER_PAGE, 'offset' => ($page - 1) * self::PER_PAGE]
        );
        return ['rows' => $rows, 'total' => $total, 'sum' => $sum];
    }
}
