<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\ChangedElsewhere;
use App\Core\Database;
use App\Core\FieldError;
use App\Core\Money;
use DomainException;
use PDOException;

/**
 * Customers who take goods on utang, and their accounts.
 *
 * A customer's figures are always added up from the records, never stored:
 *   borrowed = total of their utang (sales of type credit) that are not voided
 *   paid     = total of their payments that are not voided
 *   returned = what returns took off their utang (credit_amount; see ReturnService)
 *   balance  = borrowed − paid − returned
 * Each utang has its own balance too: its total − the parts of payments applied to it − its returns.
 */
final class CustomerService
{
    public const NAME_MAX = 100;
    public const PER_PAGE = 25;
    public const FILTERS = ['all' => 'All customers', 'owing' => 'With a balance', 'paid' => 'Fully paid', 'none' => 'No utang yet'];
    public const SORTS = ['name' => 'Name', 'balance' => 'Highest balance', 'recent' => 'Latest activity', 'oldest' => 'Registered first'];

    /** Borrowed, paid and latest activity of customer c, for SELECT lists. */
    private const TOTALS_SQL = "
        COALESCE((SELECT SUM(s.total_amount) FROM sales s
                   WHERE s.customer_id = c.id AND s.type = 'credit' AND s.status = 'completed'), 0) AS borrowed,
        COALESCE((SELECT SUM(p.amount) FROM customer_payments p
                   WHERE p.customer_id = c.id AND p.status = 'recorded'), 0) AS paid,
        COALESCE((SELECT SUM(r.credit_amount) FROM sale_returns r JOIN sales s ON s.id = r.sale_id
                   WHERE s.customer_id = c.id AND s.status = 'completed'), 0) AS returned,
        (SELECT COUNT(*) FROM sales s WHERE s.customer_id = c.id AND s.type = 'credit' AND s.status = 'completed') AS utang_count,
        GREATEST(COALESCE((SELECT MAX(s.created_at) FROM sales s WHERE s.customer_id = c.id), c.created_at),
                 COALESCE((SELECT MAX(p.created_at) FROM customer_payments p WHERE p.customer_id = c.id), c.created_at)) AS last_activity";

    /**
     * Customers matching the filters, one page at a time.
     *
     * @param array{q: string, status: string, sort: string} $filters
     * @return array{rows: list<array>, total: int}
     */
    public static function search(array $filters, int $page): array
    {
        $where = ['1 = 1'];
        $params = [];
        $q = trim($filters['q'] ?? '');
        if ($q !== '') {
            $text = '(t.name LIKE :name OR t.phone LIKE :phone OR t.address LIKE :address)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params += ['name' => $like, 'phone' => $like, 'address' => $like];
            if (preg_match('/^(?:c-?|#)?0*(\d{1,9})$/i', $q, $m) === 1) {
                $text = "(t.id = :id OR {$text})";
                $params['id'] = (int) $m[1];
            }
            $where[] = $text;
        }
        $where[] = match ($filters['status'] ?? 'all') {
            'owing' => 't.borrowed - t.paid - t.returned > 0',
            'paid' => 't.borrowed > 0 AND t.borrowed - t.paid - t.returned = 0',
            'none' => 't.borrowed = 0',
            default => '1 = 1',
        };
        $order = match ($filters['sort'] ?? 'name') {
            'balance' => 't.borrowed - t.paid - t.returned DESC, t.name',
            'recent' => 't.last_activity DESC, t.name',
            'oldest' => 't.created_at, t.id',
            default => 't.name',
        };
        $from = '(SELECT c.*, ' . self::TOTALS_SQL . ' FROM customers c) t';
        $whereSql = implode(' AND ', $where);
        $total = (int) Database::value("SELECT COUNT(*) FROM {$from} WHERE {$whereSql}", $params);
        $rows = Database::rows(
            "SELECT t.* FROM {$from} WHERE {$whereSql} ORDER BY {$order} LIMIT :limit OFFSET :offset",
            $params + ['limit' => self::PER_PAGE, 'offset' => ($page - 1) * self::PER_PAGE]
        );
        return ['rows' => array_map(self::withMoney(...), $rows), 'total' => $total];
    }

    /** A customer with their totals (borrowed, paid, balance in centavos), or null. */
    public static function find(int $id): ?array
    {
        $row = Database::row('SELECT c.*, ' . self::TOTALS_SQL . ' FROM customers c WHERE c.id = :id', ['id' => $id]);
        return $row === null ? null : self::withMoney($row);
    }

    /** A customer by exact name (letter case and spaces around it ignored), or null. */
    public static function findByName(string $name): ?array
    {
        $id = Database::value('SELECT id FROM customers WHERE name = :name', ['name' => trim($name)]);
        return $id === null ? null : self::find((int) $id);
    }

    /** What the customer owes now, in centavos. Call inside a transaction after locking the customer to rely on it. */
    public static function balance(int $id): int
    {
        $borrowed = Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(total_amount), 0) FROM sales WHERE customer_id = :id AND type = 'credit' AND status = 'completed'",
            ['id' => $id]
        ));
        $paid = Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE customer_id = :id AND status = 'recorded'",
            ['id' => $id]
        ));
        $returned = Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(r.credit_amount), 0) FROM sale_returns r JOIN sales s ON s.id = r.sale_id
              WHERE s.customer_id = :id AND s.status = 'completed'",
            ['id' => $id]
        ));
        return $borrowed - $paid - $returned;
    }

    /** Locks the customer's row for the rest of the transaction (so balances are read and changed one at a time). */
    public static function lock(int $id): array
    {
        Database::requireTransaction();
        $row = Database::row('SELECT * FROM customers WHERE id = :id FOR UPDATE', ['id' => $id]);
        if ($row === null) {
            throw new DomainException('That customer no longer exists.');
        }
        return $row;
    }

    /**
     * Adds a customer.
     *
     * @param array{name: string, phone: string, address: string} $data validated values
     * @throws FieldError when the name is already used
     */
    public static function create(array $data): int
    {
        try {
            Database::run(
                'INSERT INTO customers (name, phone, address) VALUES (:name, :phone, :address)',
                self::params($data)
            );
        } catch (PDOException $e) {
            throw self::friendly($e);
        }
        return (int) Database::pdo()->lastInsertId();
    }

    /**
     * @param array{name: string, phone: string, address: string} $data
     * @param ?string $version editVersion() of the customer when the edit form was opened; when it no
     *                         longer matches, the details were changed since and nothing is saved
     */
    public static function update(int $id, array $data, ?string $version = null): void
    {
        try {
            Database::transaction(static function () use ($id, $data, $version): void {
                $current = Database::row('SELECT name, phone, address FROM customers WHERE id = :id FOR UPDATE', ['id' => $id]);
                if ($current === null) {
                    throw new DomainException('That customer no longer exists.');
                }
                if ($version !== null && !hash_equals(self::editVersion($current), $version)) {
                    throw new ChangedElsewhere('These details were changed on another device (or in another tab) after you opened '
                        . 'this form, so your changes were not saved. The form now shows the current details: make your changes again.');
                }
                Database::run(
                    'UPDATE customers SET name = :name, phone = :phone, address = :address, updated_at = NOW() WHERE id = :id',
                    self::params($data) + ['id' => $id]
                );
            });
        } catch (PDOException $e) {
            throw self::friendly($e);
        }
    }

    /**
     * A fingerprint of the details the edit form changes (see update()).
     *
     * @param array<string, mixed> $customer a customers row
     */
    public static function editVersion(array $customer): string
    {
        return hash('sha256', json_encode(
            [(string) $customer['name'], (string) ($customer['phone'] ?? ''), (string) ($customer['address'] ?? '')],
            JSON_THROW_ON_ERROR
        ));
    }

    /** Why a customer cannot be deleted (any utang or payment, even voided), or null. */
    public static function deleteBlocker(int $id): ?string
    {
        $records = (int) Database::value('SELECT COUNT(*) FROM sales WHERE customer_id = :id', ['id' => $id])
            + (int) Database::value('SELECT COUNT(*) FROM customer_payments WHERE customer_id = :id', ['id' => $id]);
        return $records > 0 ? 'This customer has utang or payment records, so the account is kept for the history.' : null;
    }

    /** Deletes a customer added by mistake, who never had any utang or payment. */
    public static function delete(int $id): void
    {
        Database::transaction(static function () use ($id): void {
            self::lock($id);
            $blocker = self::deleteBlocker($id);
            if ($blocker !== null) {
                throw new DomainException($blocker);
            }
            Database::run('DELETE FROM customers WHERE id = :id', ['id' => $id]);
        });
    }

    /**
     * Totals for the utang overview.
     *
     * @return array{customers: int, owing: int, paid_up: int, receivables: int, borrowed: int, payments: int, returned: int}
     */
    public static function stats(): array
    {
        $rows = Database::rows('SELECT ' . self::TOTALS_SQL . ' FROM customers c');
        $stats = ['customers' => count($rows), 'owing' => 0, 'paid_up' => 0, 'receivables' => 0, 'borrowed' => 0, 'payments' => 0, 'returned' => 0];
        foreach ($rows as $row) {
            $row = self::withMoney($row);
            $stats['borrowed'] += $row['borrowed'];
            $stats['payments'] += $row['paid'];
            $stats['returned'] += $row['returned'];
            $stats['receivables'] += $row['balance'];
            if ($row['balance'] > 0) {
                $stats['owing']++;
            } elseif ($row['borrowed'] > 0) {
                $stats['paid_up']++;
            }
        }
        return $stats;
    }

    /**
     * Customers for the pickers on the utang and payment forms: id, name and balance, by name.
     *
     * @return list<array{id: int, name: string, balance: int}>
     */
    public static function options(): array
    {
        return array_map(static function (array $row): array {
            $row = self::withMoney($row);
            return ['id' => (int) $row['id'], 'name' => $row['name'], 'balance' => $row['balance']];
        }, Database::rows('SELECT c.id, c.name, ' . self::TOTALS_SQL . ' FROM customers c ORDER BY c.name'));
    }

    /**
     * The customer's utang transactions (voided ones too, marked), oldest first, each with what was
     * paid on it, what is left and its status: unpaid, partial, paid or voided.
     */
    public static function utang(int $customerId): array
    {
        return array_map(self::withUtangStatus(...), Database::rows(
            "SELECT s.*, " . self::PAID_SQL . "
               FROM sales s
              WHERE s.customer_id = :id AND s.type = 'credit'
              ORDER BY s.created_at, s.id",
            ['id' => $customerId]
        ));
    }

    /**
     * The continuous utang ledger: every item the customer ever took on utang, from every utang
     * transaction, oldest first, with the product's image and the status of the utang it is in.
     */
    public static function ledger(int $customerId, ?string $from = null, ?string $to = null): array
    {
        $where = "s.customer_id = :id AND s.type = 'credit'";
        $params = ['id' => $customerId];
        if ($from !== null) {
            $where .= ' AND s.created_at >= :from';
            $params['from'] = $from . ' 00:00:00';
        }
        if ($to !== null) {
            $where .= ' AND s.created_at < :to + INTERVAL 1 DAY';
            $params['to'] = $to . ' 00:00:00';
        }
        return array_map(self::withUtangStatus(...), Database::rows(
            "SELECT si.id AS item_id, si.product_id, si.quantity, si.unit_price, si.line_total, si.line_cost,
                    p.name AS product_name, p.unit, p.image_path, p.image_url,
                    (SELECT COALESCE(SUM(ri.quantity), 0) FROM sale_return_items ri WHERE ri.sale_item_id = si.id) AS returned_qty,
                    s.id, s.total_amount, s.status, s.created_at, " . self::PAID_SQL . "
               FROM sale_items si
               JOIN sales s ON s.id = si.sale_id
               JOIN products p ON p.id = si.product_id
              WHERE {$where}
              ORDER BY s.created_at, s.id, si.id",
            $params
        ));
    }

    /** The customer's payments, newest first, each with how it was split ('allocations'). */
    public static function payments(int $customerId): array
    {
        $payments = Database::rows(
            'SELECT * FROM customer_payments WHERE customer_id = :id ORDER BY created_at DESC, id DESC',
            ['id' => $customerId]
        );
        foreach ($payments as &$payment) {
            $payment['allocations'] = PaymentService::allocations((int) $payment['id']);
        }
        return $payments;
    }

    /**
     * An account statement: the balance before $from, then every utang, payment and return up to $to
     * in order with the running balance, and the balance at the end. Voided records are left out.
     * A return's amount is what it took off the utang (its credit); a cash refund is shown with it.
     * Null dates mean from the first record / up to now.
     *
     * @return array{opening: int, closing: int, borrowed: int, paid: int, returned: int, entries: list<array>}
     */
    public static function statement(int $customerId, ?string $from, ?string $to): array
    {
        $fromAt = ($from ?? '1000-01-01') . ' 00:00:00';
        $toAt = ($to ?? '9999-12-30') . ' 00:00:00';
        $borrowedBefore = Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(total_amount), 0) FROM sales
              WHERE customer_id = :id AND type = 'credit' AND status = 'completed' AND created_at < :from",
            ['id' => $customerId, 'from' => $fromAt]
        ));
        $paidBefore = Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(amount), 0) FROM customer_payments
              WHERE customer_id = :id AND status = 'recorded' AND created_at < :from",
            ['id' => $customerId, 'from' => $fromAt]
        ));
        $returnedBefore = Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(r.credit_amount), 0) FROM sale_returns r JOIN sales s ON s.id = r.sale_id
              WHERE s.customer_id = :id AND s.status = 'completed' AND r.created_at < :from",
            ['id' => $customerId, 'from' => $fromAt]
        ));
        $opening = $borrowedBefore - $paidBefore - $returnedBefore;

        $entries = [];
        foreach (Database::rows(
            "SELECT id, total_amount, notes, created_at FROM sales
              WHERE customer_id = :id AND type = 'credit' AND status = 'completed'
                AND created_at >= :from AND created_at < :to + INTERVAL 1 DAY",
            ['id' => $customerId, 'from' => $fromAt, 'to' => $toAt]
        ) as $sale) {
            $entries[] = ['kind' => 'utang', 'id' => (int) $sale['id'], 'at' => $sale['created_at'], 'notes' => $sale['notes'],
                'amount' => Money::fromDecimal($sale['total_amount']), 'items' => SalesService::items((int) $sale['id'])];
        }
        foreach (Database::rows(
            "SELECT id, amount, notes, created_at FROM customer_payments
              WHERE customer_id = :id AND status = 'recorded'
                AND created_at >= :from AND created_at < :to + INTERVAL 1 DAY",
            ['id' => $customerId, 'from' => $fromAt, 'to' => $toAt]
        ) as $payment) {
            $entries[] = ['kind' => 'payment', 'id' => (int) $payment['id'], 'at' => $payment['created_at'], 'notes' => $payment['notes'],
                'amount' => Money::fromDecimal($payment['amount']), 'allocations' => PaymentService::allocations((int) $payment['id'])];
        }
        foreach (Database::rows(
            "SELECT r.id, r.sale_id, r.credit_amount, r.refund_amount, r.reason, r.notes, r.created_at
               FROM sale_returns r JOIN sales s ON s.id = r.sale_id
              WHERE s.customer_id = :id AND s.status = 'completed'
                AND r.created_at >= :from AND r.created_at < :to + INTERVAL 1 DAY",
            ['id' => $customerId, 'from' => $fromAt, 'to' => $toAt]
        ) as $return) {
            $entries[] = ['kind' => 'return', 'id' => (int) $return['id'], 'at' => $return['created_at'], 'notes' => $return['notes'],
                'sale_id' => (int) $return['sale_id'], 'reason' => $return['reason'],
                'amount' => Money::fromDecimal($return['credit_amount']), 'refund' => Money::fromDecimal($return['refund_amount']),
                'items' => ReturnService::items((int) $return['id'])];
        }
        // Oldest first; at the same second an utang comes before a payment or return made on it.
        $order = ['utang' => 0, 'payment' => 1, 'return' => 2];
        usort($entries, static fn (array $a, array $b): int => [$a['at'], $order[$a['kind']], $a['id']]
            <=> [$b['at'], $order[$b['kind']], $b['id']]);

        $balance = $opening;
        $borrowed = $paid = $returned = 0;
        foreach ($entries as &$entry) {
            if ($entry['kind'] === 'utang') {
                $balance += $entry['amount'];
                $borrowed += $entry['amount'];
            } elseif ($entry['kind'] === 'payment') {
                $balance -= $entry['amount'];
                $paid += $entry['amount'];
            } else {
                $balance -= $entry['amount'];
                $returned += $entry['amount'];
            }
            $entry['balance'] = $balance;
        }
        return ['opening' => $opening, 'closing' => $balance, 'borrowed' => $borrowed, 'paid' => $paid, 'returned' => $returned, 'entries' => $entries];
    }

    public const UTANG_STATUSES = ['open' => 'Not fully paid', 'unpaid' => 'Unpaid', 'partial' => 'Partly paid', 'paid' => 'Paid', 'voided' => 'Voided', 'all' => 'All utang'];
    public const UTANG_SORTS = ['newest' => 'Newest first', 'oldest' => 'Oldest first', 'balance' => 'Highest balance', 'amount' => 'Highest amount'];

    /**
     * Utang transactions of all customers matching the filters, with customer name, paid,
     * remaining and payment status. q: a customer's name or an utang number (U-000123).
     *
     * @param array{q?: string, status?: string, from?: ?string, to?: ?string, sort?: string} $filters
     * @return array{rows: list<array>, total: int, remaining: int} remaining: what the matching utang still owe
     */
    public static function utangSearch(array $filters, int $page, int $perPage = self::PER_PAGE): array
    {
        $where = ['1 = 1'];
        $params = [];
        $where[] = match ($filters['status'] ?? 'open') {
            'unpaid' => "t.status = 'completed' AND t.paid_amount = 0 AND t.paid_amount + t.credited_amount < t.total_amount",
            'partial' => "t.status = 'completed' AND t.paid_amount > 0 AND t.paid_amount + t.credited_amount < t.total_amount",
            'paid' => "t.status = 'completed' AND t.paid_amount + t.credited_amount >= t.total_amount",
            'voided' => "t.status = 'voided'",
            'all' => '1 = 1',
            default => "t.status = 'completed' AND t.paid_amount + t.credited_amount < t.total_amount",
        };
        if (($filters['from'] ?? null) !== null) {
            $where[] = 't.created_at >= :from';
            $params['from'] = $filters['from'] . ' 00:00:00';
        }
        if (($filters['to'] ?? null) !== null) {
            $where[] = 't.created_at < :to + INTERVAL 1 DAY';
            $params['to'] = $filters['to'] . ' 00:00:00';
        }
        $q = trim($filters['q'] ?? '');
        if ($q !== '') {
            $text = 't.customer_name LIKE :name';
            $params['name'] = '%' . addcslashes($q, '%_\\') . '%';
            if (preg_match('/^(?:u-?|#)?0*(\d{1,10})$/i', $q, $m) === 1) {
                $text = "(t.id = :id OR {$text})";
                $params['id'] = (int) $m[1];
            }
            $where[] = $text;
        }
        $order = match ($filters['sort'] ?? 'newest') {
            'oldest' => 't.created_at, t.id',
            'balance' => "(CASE WHEN t.status = 'completed' THEN t.total_amount - t.paid_amount - t.credited_amount ELSE 0 END) DESC, t.created_at",
            'amount' => 't.total_amount DESC, t.created_at DESC',
            default => 't.created_at DESC, t.id DESC',
        };
        $from = "(SELECT s.*, c.name AS customer_name, " . self::PAID_SQL . "
                    FROM sales s JOIN customers c ON c.id = s.customer_id WHERE s.type = 'credit') t";
        $whereSql = implode(' AND ', $where);
        $total = (int) Database::value("SELECT COUNT(*) FROM {$from} WHERE {$whereSql}", $params);
        $remaining = Money::fromDecimal((string) Database::value(
            "SELECT COALESCE(SUM(t.total_amount - t.paid_amount - t.credited_amount), 0) FROM {$from} WHERE {$whereSql} AND t.status = 'completed'",
            $params
        ));
        $rows = Database::rows(
            "SELECT t.*,
                    (SELECT COUNT(*) FROM sale_items i WHERE i.sale_id = t.id) AS line_count,
                    (SELECT GROUP_CONCAT(CONCAT(p.name, ' × ', i.quantity) ORDER BY i.id SEPARATOR ', ')
                       FROM sale_items i JOIN products p ON p.id = i.product_id WHERE i.sale_id = t.id) AS item_list
               FROM {$from} WHERE {$whereSql} ORDER BY {$order} LIMIT :limit OFFSET :offset",
            $params + ['limit' => $perPage, 'offset' => ($page - 1) * $perPage]
        );
        return ['rows' => array_map(self::withUtangStatus(...), $rows), 'total' => $total, 'remaining' => $remaining];
    }

    /** One utang's paid, remaining and payment_status (see withUtangStatus()). */
    public static function utangStatus(int $saleId): array
    {
        return self::withUtangStatus(Database::row(
            'SELECT s.total_amount, s.status, ' . self::PAID_SQL . ' FROM sales s WHERE s.id = :id',
            ['id' => $saleId]
        ) ?? ['total_amount' => '0', 'status' => 'voided', 'paid_amount' => '0', 'credited_amount' => '0']);
    }

    /** @return array{unpaid: int, partial: int, paid: int, voided: int} how many utang are in each state */
    public static function utangCounts(): array
    {
        $counts = ['unpaid' => 0, 'partial' => 0, 'paid' => 0, 'voided' => 0];
        foreach (Database::rows(
            "SELECT s.total_amount, s.status, " . self::PAID_SQL . " FROM sales s WHERE s.type = 'credit'"
        ) as $row) {
            $counts[self::withUtangStatus($row)['payment_status']]++;
        }
        return $counts;
    }

    /**
     * What has been paid on utang s (payments not voided), and what returns took off it
     * (credited_amount), for SELECT lists.
     */
    public const PAID_SQL = "COALESCE((SELECT SUM(a.amount) FROM payment_allocations a
                       JOIN customer_payments cp ON cp.id = a.payment_id AND cp.status = 'recorded'
                      WHERE a.sale_id = s.id), 0) AS paid_amount,
                    COALESCE((SELECT SUM(sr.credit_amount) FROM sale_returns sr WHERE sr.sale_id = s.id), 0) AS credited_amount";

    /**
     * Adds paid, credited (taken off by returns), remaining (centavos) and payment_status (unpaid,
     * partial, paid, voided) to an utang row. An utang settled by payments and returns is paid.
     */
    public static function withUtangStatus(array $row): array
    {
        $total = Money::fromDecimal((string) $row['total_amount']);
        $paid = Money::fromDecimal((string) $row['paid_amount']);
        $credited = Money::fromDecimal((string) ($row['credited_amount'] ?? '0'));
        $remaining = $total - $paid - $credited;
        $row['paid'] = $paid;
        $row['credited'] = $credited;
        $row['remaining'] = $row['status'] === 'voided' ? 0 : $remaining;
        $row['payment_status'] = $row['status'] === 'voided' ? 'voided' : ($remaining <= 0 ? 'paid' : ($paid === 0 ? 'unpaid' : 'partial'));
        return $row;
    }

    private static function withMoney(array $row): array
    {
        $row['borrowed'] = Money::fromDecimal((string) $row['borrowed']);
        $row['paid'] = Money::fromDecimal((string) $row['paid']);
        $row['returned'] = Money::fromDecimal((string) ($row['returned'] ?? '0'));
        $row['balance'] = $row['borrowed'] - $row['paid'] - $row['returned'];
        return $row;
    }

    private static function params(array $data): array
    {
        return [
            'name' => $data['name'],
            'phone' => ($data['phone'] ?? '') === '' ? null : $data['phone'],
            'address' => ($data['address'] ?? '') === '' ? null : $data['address'],
        ];
    }

    private static function friendly(PDOException $e): FieldError|PDOException
    {
        return Database::duplicateKey($e) === 'uq_customers_name'
            ? new FieldError('name', 'A customer with this name already exists. To add a different person with the same name, add a detail, e.g. “Maria Santos (Purok 2)”.')
            : $e;
    }
}
