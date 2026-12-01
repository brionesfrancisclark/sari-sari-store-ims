<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AlreadySaved;
use App\Core\Database;
use App\Core\Money;
use DomainException;
use PDOException;

/**
 * Sales: one transaction with one or more products, either a cash sale (paid at the counter) or an
 * utang (type credit: taken by a customer, paid later through PaymentService). Saving one deducts the
 * stock through InventoryService and freezes each line's selling price and purchase cost, all in one
 * database transaction, so it is saved completely or not at all.
 *
 *   Subtotal (line_total)        = quantity × selling price at the time
 *   Total (total_amount)         = sum of the subtotals
 *   Cost of goods (total_cost)   = sum of the line costs (purchase cost of the units, saved then)
 *
 * A cash sale is money received at once. An utang is not: it counts as money only as it is paid
 * (see PaymentService and ReportService::cashTotals()).
 */
final class SalesService
{
    public const MAX_LINES = 100;
    public const PER_PAGE = 25;
    public const PAGE_SIZES = [10, 25, 50, 100];   // choices for "Rows per page" on Sales history
    public const STATUSES = ['all' => 'All', 'completed' => 'Completed', 'voided' => 'Voided'];
    public const TYPES = ['all' => 'Cash and utang', 'cash' => 'Cash sales', 'credit' => 'Utang'];

    /**
     * Records a sale and returns its id.
     *
     * @param list<array{product_id: int, quantity: int, expected_price: int}> $lines
     *        expected_price is the price (centavos) the cart showed. If a product's price changed
     *        since, the sale is refused, so a customer is never charged a price nobody saw.
     * @param ?int $amountPaid cash received in centavos, or null for the exact amount
     * @throws AlreadySaved when this same sale form was already saved (double-click, refresh)
     */
    public static function create(array $lines, ?int $amountPaid, string $notes, string $formToken): int
    {
        return self::record($lines, null, $amountPaid, $notes, $formToken);
    }

    /**
     * Records an utang: the customer takes the items now and pays later. The stock leaves at once;
     * the customer's balance grows by the total. Returns the utang's id.
     *
     * @param int|array{name: string, phone: string, address: string} $customer an existing customer's id,
     *        or the details of a new customer to add in the same step
     * @param list<array{product_id: int, quantity: int, expected_price: int}> $lines see create()
     * @throws AlreadySaved when this same form was already saved
     */
    public static function createUtang(int|array $customer, array $lines, string $notes, string $formToken): int
    {
        return self::record($lines, $customer, null, $notes, $formToken);
    }

    /** Saves a cash sale ($customer null) or an utang. */
    private static function record(array $lines, int|array|null $customer, ?int $amountPaid, string $notes, string $formToken): int
    {
        $lines = self::mergeLines($lines);
        if ($lines === []) {
            throw new DomainException('The cart is empty. Add at least one product.');
        }
        if (count($lines) > self::MAX_LINES) {
            throw new DomainException('A sale can have at most ' . self::MAX_LINES . ' different products.');
        }
        $isUtang = $customer !== null;

        try {
            // Read committed: the customer's balance is read after their record is locked, so an utang
            // saved a moment earlier on another device (the computer or a phone) is always included.
            return Database::transaction(static function () use ($lines, $customer, $isUtang, $amountPaid, $notes, $formToken): int {
                // The same form sent again (double-click, refresh): it was saved, so do not check or save it again.
                $saved = Database::value('SELECT id FROM sales WHERE form_token = :token', ['token' => $formToken]);
                if ($saved !== null) {
                    throw new AlreadySaved((int) $saved);
                }
                // An utang locks the customer first, so their balance is read and changed one at a time.
                $customerId = null;
                $balanceBefore = null;
                if ($isUtang) {
                    $customerId = is_array($customer) ? CustomerService::create($customer) : $customer;
                    CustomerService::lock($customerId);
                    $balanceBefore = CustomerService::balance($customerId);
                }
                $products = self::lockProducts(array_column($lines, 'product_id'));
                $total = 0;
                $problems = [];
                foreach ($lines as $line) {
                    $product = $products[$line['product_id']] ?? null;
                    if ($product === null) {
                        $problems[] = 'A product in the cart no longer exists.';
                        continue;
                    }
                    $price = Money::fromDecimal($product['selling_price']);
                    if ((int) $product['is_active'] === 0) {
                        $problems[] = "“{$product['name']}” is archived and cannot be sold.";
                    } elseif ($price !== $line['expected_price']) {
                        $problems[] = "The price of “{$product['name']}” is now " . Money::format($price) . '.';
                    } elseif ($line['quantity'] > (int) $product['stock_qty']) {
                        $problems[] = 'Only ' . number_format((int) $product['stock_qty']) . " of “{$product['name']}” left in stock.";
                    }
                    $total += $line['quantity'] * $price;
                }
                if ($problems !== []) {
                    throw new DomainException(implode(' ', $problems) . ' Check the cart, then complete the sale again.');
                }
                if ($isUtang && $total <= 0) {
                    throw new DomainException('An utang must be more than ₱0.00.');
                }
                if ($amountPaid !== null && $amountPaid < $total) {
                    throw new DomainException('The cash received (' . Money::format($amountPaid) . ') is less than the total ('
                        . Money::format($total) . ').');
                }
                $paid = $isUtang ? 0 : ($amountPaid ?? $total);

                Database::run(
                    'INSERT INTO sales (type, customer_id, total_amount, total_cost, amount_paid, change_given, balance_before, notes, form_token)
                     VALUES (:type, :customer, :total, 0, :paid, :change, :before, :notes, :token)',
                    [
                        'type' => $isUtang ? 'credit' : 'cash',
                        'customer' => $customerId,
                        'total' => Money::toDecimal($total),
                        'paid' => Money::toDecimal($paid),
                        'change' => Money::toDecimal($isUtang ? 0 : $paid - $total),
                        'before' => $balanceBefore === null ? null : Money::toDecimal($balanceBefore),
                        'notes' => $notes === '' ? null : $notes,
                        'token' => $formToken,
                    ]
                );
                $saleId = (int) Database::pdo()->lastInsertId();

                $totalCost = 0;
                foreach ($lines as $line) {
                    $price = Money::fromDecimal($products[$line['product_id']]['selling_price']);
                    InventoryService::sell(
                        $line['product_id'],
                        $line['quantity'],
                        static function (int $cost) use ($saleId, $line, $price, &$totalCost): int {
                            Database::run(
                                'INSERT INTO sale_items (sale_id, product_id, quantity, unit_price, line_total, unit_cost, line_cost)
                                 VALUES (:sale, :product, :quantity, :unit_price, :line_total, :unit_cost, :line_cost)',
                                [
                                    'sale' => $saleId,
                                    'product' => $line['product_id'],
                                    'quantity' => $line['quantity'],
                                    'unit_price' => Money::toDecimal($price),
                                    'line_total' => Money::toDecimal($line['quantity'] * $price),
                                    'unit_cost' => Money::toDecimal(Money::mulDiv($cost, 100, $line['quantity']), Money::COST_DECIMALS),
                                    'line_cost' => Money::toDecimal($cost),
                                ]
                            );
                            $totalCost += $cost;
                            return (int) Database::pdo()->lastInsertId();
                        }
                    );
                }
                Database::run('UPDATE sales SET total_cost = :cost WHERE id = :id', [
                    'cost' => Money::toDecimal($totalCost),
                    'id' => $saleId,
                ]);
                return $saleId;
            }, readCommitted: true);
        } catch (PDOException $e) {
            if (Database::duplicateKey($e) === 'uq_sales_form_token') {
                throw new AlreadySaved((int) Database::value('SELECT id FROM sales WHERE form_token = :token', ['token' => $formToken]));
            }
            throw $e;
        }
    }

    /**
     * Voids a sale or an utang: every line's stock comes back at exactly the cost it left with, and
     * the record is kept, marked voided, so it no longer counts anywhere. An utang with payments
     * applied to it cannot be voided until those payments are voided. A sale or utang with returns
     * cannot be voided (the returns already took part of it back); return the rest instead.
     */
    public static function void(int $id, string $reason): void
    {
        // Read committed: the payments and returns counted below are read after the sale (and its
        // customer) are locked, so one saved a moment earlier on another device is always seen.
        Database::transaction(static function () use ($id, $reason): void {
            $customerId = Database::value('SELECT customer_id FROM sales WHERE id = :id', ['id' => $id]);
            if ($customerId !== null) {
                CustomerService::lock((int) $customerId);
            }
            $sale = Database::row('SELECT id, type, status FROM sales WHERE id = :id FOR UPDATE', ['id' => $id]);
            if ($sale === null) {
                throw new DomainException('That sale no longer exists.');
            }
            if ($sale['status'] !== 'completed') {
                throw new DomainException('This ' . ($sale['type'] === 'credit' ? 'utang' : 'sale') . ' was already voided.');
            }
            $returns = (int) Database::value('SELECT COUNT(*) FROM sale_returns WHERE sale_id = :id', ['id' => $id]);
            if ($returns > 0) {
                throw new DomainException('Items were already returned from this ' . ($sale['type'] === 'credit' ? 'utang' : 'sale')
                    . ', so it cannot be voided. Record a return for the rest of the items instead.');
            }
            if ($sale['type'] === 'credit') {
                $payments = (int) Database::value(
                    "SELECT COUNT(*) FROM payment_allocations a JOIN customer_payments p ON p.id = a.payment_id AND p.status = 'recorded'
                      WHERE a.sale_id = :id",
                    ['id' => $id]
                );
                if ($payments > 0) {
                    throw new DomainException('Payments were applied to this utang. Void those payments first (see below), then void the utang.');
                }
            }
            $items = Database::rows(
                'SELECT id, product_id, quantity, line_cost FROM sale_items WHERE sale_id = :id ORDER BY product_id, id',
                ['id' => $id]
            );
            foreach ($items as $item) {
                InventoryService::voidSale(
                    (int) $item['product_id'],
                    (int) $item['quantity'],
                    Money::fromDecimal($item['line_cost']),
                    (int) $item['id'],
                    $reason
                );
            }
            Database::run(
                "UPDATE sales SET status = 'voided', voided_at = NOW(), void_reason = :reason WHERE id = :id",
                ['reason' => $reason, 'id' => $id]
            );
        }, readCommitted: true);
    }

    /** A sale or utang, with the customer's name for an utang, or null. */
    public static function find(int $id): ?array
    {
        return Database::row(
            'SELECT s.*, c.name AS customer_name, c.phone AS customer_phone, c.address AS customer_address
               FROM sales s LEFT JOIN customers c ON c.id = s.customer_id
              WHERE s.id = :id',
            ['id' => $id]
        );
    }

    /** The lines of a sale, with each product's name, unit and image. */
    public static function items(int $id): array
    {
        return Database::rows(
            'SELECT si.*, p.name AS product_name, p.unit, p.image_path, p.image_url
               FROM sale_items si JOIN products p ON p.id = si.product_id
              WHERE si.sale_id = :id
              ORDER BY si.id',
            ['id' => $id]
        );
    }

    /**
     * Sales matching the filters, newest first, with their items listed.
     *
     * @param array{q: string, from: ?string, to: ?string, status: string, type?: string} $filters
     * @return array{rows: list<array>, total: int}
     */
    public static function search(array $filters, int $page, int $perPage = self::PER_PAGE): array
    {
        [$where, $params] = self::where($filters);
        $total = (int) Database::value("SELECT COUNT(*) FROM sales s LEFT JOIN customers c ON c.id = s.customer_id WHERE {$where}", $params);
        $rows = Database::rows(
            "SELECT s.*, c.name AS customer_name, " . CustomerService::PAID_SQL . ",
                    (SELECT SUM(i.quantity) FROM sale_items i WHERE i.sale_id = s.id) AS units,
                    (SELECT GROUP_CONCAT(CONCAT(p.name, ' × ', i.quantity) ORDER BY i.id SEPARATOR ', ')
                       FROM sale_items i JOIN products p ON p.id = i.product_id
                      WHERE i.sale_id = s.id) AS item_list
               FROM sales s LEFT JOIN customers c ON c.id = s.customer_id
              WHERE {$where}
              ORDER BY s.id DESC
              LIMIT :limit OFFSET :offset",
            $params + ['limit' => $perPage, 'offset' => ($page - 1) * $perPage]
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Totals of the completed records matching the filters (voided ones never count): cash sales
     * (money received at the counter) and utang given (not money until paid), kept apart.
     *
     * @return array{cash_count: int, cash: int, cash_cost: int, cash_profit: int, utang_count: int, utang: int} centavos
     */
    public static function summary(array $filters): array
    {
        [$where, $params] = self::where(['status' => 'completed'] + $filters);
        $totals = ['cash_count' => 0, 'cash' => 0, 'cash_cost' => 0, 'utang_count' => 0, 'utang' => 0, 'utang_cost' => 0];
        foreach (Database::rows(
            "SELECT s.type, COUNT(*) AS n, COALESCE(SUM(s.total_amount), 0) AS total, COALESCE(SUM(s.total_cost), 0) AS cost
               FROM sales s LEFT JOIN customers c ON c.id = s.customer_id WHERE {$where} GROUP BY s.type",
            $params
        ) as $row) {
            $key = $row['type'] === 'credit' ? 'utang' : 'cash';
            $totals[$key . '_count'] = (int) $row['n'];
            $totals[$key] = Money::fromDecimal((string) $row['total']);
            $totals[$key . '_cost'] = Money::fromDecimal((string) $row['cost']);
        }
        $totals['cash_profit'] = $totals['cash'] - $totals['cash_cost'];
        return $totals;
    }

    /** @return array{0: string, 1: array} the WHERE clause for the filters and its values */
    private static function where(array $filters): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (in_array($filters['status'] ?? 'all', ['completed', 'voided'], true)) {
            $where[] = 's.status = :status';
            $params['status'] = $filters['status'];
        }
        if (in_array($filters['type'] ?? 'all', ['cash', 'credit'], true)) {
            $where[] = 's.type = :type';
            $params['type'] = $filters['type'];
        }
        if (($filters['customer'] ?? null) !== null) {
            $where[] = 's.customer_id = :customer';
            $params['customer'] = $filters['customer'];
        }
        if (($filters['from'] ?? null) !== null) {
            $where[] = 's.created_at >= :from';
            $params['from'] = $filters['from'] . ' 00:00:00';
        }
        if (($filters['to'] ?? null) !== null) {
            $where[] = 's.created_at < :to + INTERVAL 1 DAY';
            $params['to'] = $filters['to'] . ' 00:00:00';
        }
        $q = trim($filters['q'] ?? '');
        if (preg_match('/^(?:[su]-?|#)0*(\d{1,10})$/i', $q, $m) === 1) {
            // A receipt number: S-000123 (cash), U-000123 (utang), s123 or #123.
            $where[] = 's.id = :sale_id';
            $params['sale_id'] = (int) $m[1];
        } elseif ($q !== '') {
            // Notes, a customer, or a product (name or barcode); plain digits may also be a receipt number.
            $text = '(s.notes LIKE :notes OR c.name LIKE :customer_name OR EXISTS (SELECT 1 FROM sale_items fi JOIN products fp ON fp.id = fi.product_id
                       WHERE fi.sale_id = s.id AND (fp.name LIKE :product OR fp.barcode = :barcode)))';
            $params['notes'] = $params['product'] = $params['customer_name'] = '%' . addcslashes($q, '%_\\') . '%';
            $params['barcode'] = $q;
            if (preg_match('/^\d{1,10}$/', $q) === 1) {
                $text = "(s.id = :sale_id OR {$text})";
                $params['sale_id'] = (int) $q;
            }
            $where[] = $text;
        }
        return [implode(' AND ', $where), $params];
    }

    /**
     * The cart lines a sale or utang form sent (items[n][product_id|quantity|price]), checked for
     * shape only; prices and stock are checked again when saving.
     *
     * @return array{lines: list<array{product_id: int, quantity: int, expected_price: int}>, cart: list<array{id: int, qty: int}>, error: ?string}
     *         cart: the lines to show again if the form is refused
     */
    public static function cartFromPost(mixed $items): array
    {
        $lines = [];
        $cart = [];
        $error = null;
        $items = is_array($items) ? array_values($items) : [];
        foreach (array_slice($items, 0, self::MAX_LINES + 1) as $item) {
            $productId = is_array($item) && is_string($item['product_id'] ?? null) && preg_match('/^[1-9]\d{0,9}$/', $item['product_id']) === 1
                ? (int) $item['product_id'] : 0;
            $quantity = is_array($item) && is_string($item['quantity'] ?? null) && preg_match('/^[1-9]\d{0,5}$/', $item['quantity']) === 1
                ? (int) $item['quantity'] : 0;
            $price = is_array($item) && is_string($item['price'] ?? null) ? Money::parse($item['price']) : null;
            if ($productId === 0 || $quantity === 0 || $price === null) {
                $error = 'A line in the cart was not valid. Check the cart and try again.';
                continue;
            }
            $lines[] = ['product_id' => $productId, 'quantity' => $quantity, 'expected_price' => $price];
            $cart[] = ['id' => $productId, 'qty' => $quantity];
        }
        return ['lines' => $lines, 'cart' => $cart, 'error' => $error];
    }

    /** One line per product: the same product added twice becomes one line. */
    private static function mergeLines(array $lines): array
    {
        $merged = [];
        foreach ($lines as $line) {
            $id = $line['product_id'];
            if (isset($merged[$id])) {
                $merged[$id]['quantity'] += $line['quantity'];
            } else {
                $merged[$id] = $line;
            }
        }
        return array_values($merged);
    }

    /** Locks the products, in id order, and returns them by id. */
    private static function lockProducts(array $productIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $productIds)));
        sort($ids);
        $params = [];
        foreach ($ids as $i => $productId) {
            $params['p' . $i] = $productId;
        }
        $placeholders = implode(', ', array_map(static fn (string $key): string => ':' . $key, array_keys($params)));
        $products = [];
        foreach (Database::rows(
            "SELECT id, name, selling_price, stock_qty, is_active FROM products WHERE id IN ({$placeholders}) ORDER BY id FOR UPDATE",
            $params
        ) as $row) {
            $products[(int) $row['id']] = $row;
        }
        return $products;
    }
}
