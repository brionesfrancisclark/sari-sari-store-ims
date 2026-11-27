<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AlreadySaved;
use App\Core\Database;
use App\Core\Money;
use DomainException;
use PDOException;

/**
 * Returns: a customer brings back some or all of what they took in a cash sale or an utang. The
 * sale itself is never changed, so its receipt, totals and payments stay as they were; the return
 * is its own record (receipt R-000123) and everything else is worked out from both.
 *
 *   Value returned (amount)  = quantity × the price it was sold for, for each line returned
 *   Cost returned (total_cost) = each line's share of the cost saved on the sale line; the last
 *                                units of a line take whatever of that cost is left, so the
 *                                returns of a whole line add up to its cost exactly
 *
 * Cash sale: the whole value is refunded in cash (refund_amount).
 * Utang: the value comes off what that utang still owes (credit_amount); anything above that (the
 * customer had already paid for the items) is refunded in cash.
 *
 * Stock: resalable items go back on the shelf at exactly the cost they left with; damaged ones
 * come back and leave again at once as a damaged stock out, so the loss is shown as a stock loss.
 *
 * Profit (cash basis, see ReportService::cashTotals()): refunds are money paid back, counted on
 * the day of the return. cost_reversed is the cost of goods sold the return takes back on that day:
 * for a cash sale, the cost of the returned units; for an utang, whatever keeps the cost recovered
 * by its payments equal to the cost of what the customer kept, once the utang is settled.
 */
final class ReturnService
{
    public const REASONS = [
        'defective' => 'Damaged or defective',
        'expired' => 'Expired',
        'wrong_item' => 'Wrong item given',
        'changed_mind' => 'Customer changed their mind',
        'other' => 'Other',
    ];

    public const CONDITIONS = ['resalable' => 'Resalable (back to stock)', 'damaged' => 'Damaged (not for sale)'];

    /**
     * The sale's lines with what can still be returned: sold, returned so far, returnable.
     *
     * @return list<array> sale_items rows plus product_name, unit, returned_qty, returned_cost, returnable
     */
    public static function returnable(int $saleId): array
    {
        $rows = Database::rows(
            'SELECT si.*, p.name AS product_name, p.unit, p.is_active,
                    COALESCE(r.qty, 0) AS returned_qty, COALESCE(r.cost, 0) AS returned_cost
               FROM sale_items si
               JOIN products p ON p.id = si.product_id
               LEFT JOIN (SELECT sale_item_id, SUM(quantity) AS qty, SUM(line_cost) AS cost
                            FROM sale_return_items GROUP BY sale_item_id) r ON r.sale_item_id = si.id
              WHERE si.sale_id = :id
              ORDER BY si.id',
            ['id' => $saleId]
        );
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['quantity'] = (int) $row['quantity'];
            $row['returned_qty'] = (int) $row['returned_qty'];
            $row['returnable'] = $row['quantity'] - $row['returned_qty'];
        }
        return $rows;
    }

    /**
     * Records a return and returns its id.
     *
     * @param list<array{sale_item_id: int, quantity: int, condition: string}> $lines
     * @throws AlreadySaved when this same return form was already saved
     * @throws DomainException when the return does not fit the sale
     */
    public static function create(int $saleId, array $lines, string $reason, string $notes, string $formToken): int
    {
        if (!isset(self::REASONS[$reason])) {
            throw new DomainException('Choose a reason for the return.');
        }
        if ($reason === 'other' && trim($notes) === '') {
            throw new DomainException('Explain the reason in the notes.');
        }
        $lines = array_values(array_filter($lines, static fn (array $l): bool => $l['quantity'] > 0));
        if ($lines === []) {
            throw new DomainException('Enter how many of at least one item are returned.');
        }
        foreach ($lines as $line) {
            if (!isset(self::CONDITIONS[$line['condition']])) {
                throw new DomainException('Choose whether each returned item can be sold again.');
            }
        }

        try {
            // Read committed: every read below, made after the locks, sees what other saves committed
            // up to that moment (not a snapshot from before the locks).
            Database::pdo()->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            return Database::transaction(static function () use ($saleId, $lines, $reason, $notes, $formToken): int {
                // Same order as voids and payments: the customer, then the sale, then its products.
                $customerId = Database::value('SELECT customer_id FROM sales WHERE id = :id', ['id' => $saleId]);
                if ($customerId !== null) {
                    CustomerService::lock((int) $customerId);
                }
                $sale = Database::row('SELECT * FROM sales WHERE id = :id FOR UPDATE', ['id' => $saleId]);
                if ($sale === null) {
                    throw new DomainException('That sale no longer exists.');
                }
                // The same form sent again (double-click, refresh): it was saved, so do not save it again.
                $saved = Database::value('SELECT id FROM sale_returns WHERE form_token = :token', ['token' => $formToken]);
                if ($saved !== null) {
                    throw new AlreadySaved((int) $saved);
                }
                if ($sale['status'] !== 'completed') {
                    throw new DomainException('This ' . ($sale['type'] === 'credit' ? 'utang' : 'sale') . ' was voided, so nothing can be returned from it.');
                }
                $isUtang = $sale['type'] === 'credit';
                $items = array_column(self::returnable($saleId), null, 'id');

                // Work out every line, in the order given, keeping running totals per sale line so two
                // lines for the same item (some resalable, some damaged) share its quantity and cost.
                $planned = [];
                $returnedQty = array_map(static fn (array $i): int => $i['returned_qty'], $items);
                $returnedCost = array_map(static fn (array $i): int => Money::fromDecimal((string) $i['returned_cost']), $items);
                foreach ($lines as $line) {
                    $item = $items[$line['sale_item_id']] ?? null;
                    if ($item === null) {
                        throw new DomainException('A returned item is not part of this sale.');
                    }
                    $id = $item['id'];
                    $left = $item['quantity'] - $returnedQty[$id];
                    if ($line['quantity'] > $left) {
                        throw new DomainException('“' . $item['product_name'] . '”: only ' . number_format($left) . ' of the '
                            . number_format($item['quantity']) . ' sold can still be returned.');
                    }
                    $lineCost = Money::fromDecimal($item['line_cost']);
                    $returnedQty[$id] += $line['quantity'];
                    $costUpTo = $returnedQty[$id] === $item['quantity']
                        ? $lineCost
                        : Money::mulDiv($lineCost, $returnedQty[$id], $item['quantity']);
                    $cost = $costUpTo - $returnedCost[$id];
                    $returnedCost[$id] = $costUpTo;
                    $price = Money::fromDecimal($item['unit_price']);
                    $planned[] = [
                        'sale_item_id' => $id,
                        'product_id' => (int) $item['product_id'],
                        'quantity' => $line['quantity'],
                        'unit_price' => $price,
                        'line_total' => $price * $line['quantity'],
                        'line_cost' => $cost,
                        'condition' => $line['condition'],
                    ];
                }
                $amount = array_sum(array_column($planned, 'line_total'));
                $cost = array_sum(array_column($planned, 'line_cost'));
                if ($amount <= 0) {
                    throw new DomainException('The items returned have no value (they were sold for ₱0.00), so there is nothing to refund.');
                }

                $credit = 0;
                $balanceBefore = null;
                if ($isUtang) {
                    $balanceBefore = CustomerService::balance((int) $customerId);
                    $status = CustomerService::utangStatus($saleId);
                    $credit = min($amount, $status['remaining']);
                    $netCost = Money::fromDecimal($sale['total_cost']) - (array_sum($returnedCost));
                    $recovered = PaymentService::recoveredCost($saleId);
                    $costReversed = $status['remaining'] - $credit === 0 ? $recovered - $netCost : max(0, $recovered - $netCost);
                } else {
                    $costReversed = $cost;
                }
                $refund = $amount - $credit;

                Database::run(
                    'INSERT INTO sale_returns (sale_id, amount, credit_amount, refund_amount, total_cost, cost_reversed, balance_before, reason, notes, form_token)
                     VALUES (:sale, :amount, :credit, :refund, :cost, :reversed, :before, :reason, :notes, :token)',
                    [
                        'sale' => $saleId,
                        'amount' => Money::toDecimal($amount),
                        'credit' => Money::toDecimal($credit),
                        'refund' => Money::toDecimal($refund),
                        'cost' => Money::toDecimal($cost),
                        'reversed' => Money::toDecimal($costReversed),
                        'before' => $balanceBefore === null ? null : Money::toDecimal($balanceBefore),
                        'reason' => $reason,
                        'notes' => trim($notes) === '' ? null : mb_substr(trim($notes), 0, 255),
                        'token' => $formToken,
                    ]
                );
                $returnId = (int) Database::pdo()->lastInsertId();
                $remarks = 'Return ' . return_number($returnId) . ' of ' . sale_number($saleId, $sale['type']) . ': ' . self::REASONS[$reason];

                // Products are locked in id order, as everywhere else, so two saves never wait on each other in a circle.
                usort($planned, static fn (array $a, array $b): int => [$a['product_id'], $a['sale_item_id']] <=> [$b['product_id'], $b['sale_item_id']]);
                foreach ($planned as $line) {
                    Database::run(
                        'INSERT INTO sale_return_items (return_id, sale_item_id, product_id, quantity, unit_price, line_total, line_cost, item_condition)
                         VALUES (:return, :item, :product, :quantity, :price, :total, :cost, :condition)',
                        [
                            'return' => $returnId,
                            'item' => $line['sale_item_id'],
                            'product' => $line['product_id'],
                            'quantity' => $line['quantity'],
                            'price' => Money::toDecimal($line['unit_price']),
                            'total' => Money::toDecimal($line['line_total']),
                            'cost' => Money::toDecimal($line['line_cost']),
                            'condition' => $line['condition'],
                        ]
                    );
                    InventoryService::saleReturn(
                        $line['product_id'],
                        $line['quantity'],
                        $line['line_cost'],
                        (int) Database::pdo()->lastInsertId(),
                        $line['condition'] === 'resalable',
                        $remarks
                    );
                }
                return $returnId;
            });
        } catch (PDOException $e) {
            if (Database::duplicateKey($e) === 'uq_sale_returns_form_token') {
                throw new AlreadySaved((int) Database::value('SELECT id FROM sale_returns WHERE form_token = :token', ['token' => $formToken]));
            }
            throw $e;
        }
    }

    /** A return with its sale's type, date and customer, or null. */
    public static function find(int $id): ?array
    {
        return Database::row(
            'SELECT r.*, s.type AS sale_type, s.created_at AS sale_created_at, s.total_amount AS sale_total,
                    s.customer_id, c.name AS customer_name
               FROM sale_returns r
               JOIN sales s ON s.id = r.sale_id
               LEFT JOIN customers c ON c.id = s.customer_id
              WHERE r.id = :id',
            ['id' => $id]
        );
    }

    /** The lines of a return, with each product's name and unit. */
    public static function items(int $returnId): array
    {
        return Database::rows(
            'SELECT ri.*, p.name AS product_name, p.unit
               FROM sale_return_items ri JOIN products p ON p.id = ri.product_id
              WHERE ri.return_id = :id
              ORDER BY ri.id',
            ['id' => $returnId]
        );
    }

    /** The returns of one sale, oldest first, each with its lines ('items'). */
    public static function forSale(int $saleId): array
    {
        $returns = Database::rows('SELECT * FROM sale_returns WHERE sale_id = :id ORDER BY created_at, id', ['id' => $saleId]);
        foreach ($returns as &$return) {
            $return['items'] = self::items((int) $return['id']);
        }
        return $returns;
    }

    /**
     * Totals of a sale's returns (centavos).
     *
     * @return array{count: int, amount: int, credit: int, refund: int, cost: int}
     */
    public static function totals(int $saleId): array
    {
        $row = Database::row(
            'SELECT COUNT(*) AS n, COALESCE(SUM(amount), 0) AS amount, COALESCE(SUM(credit_amount), 0) AS credit,
                    COALESCE(SUM(refund_amount), 0) AS refund, COALESCE(SUM(total_cost), 0) AS cost
               FROM sale_returns WHERE sale_id = :id',
            ['id' => $saleId]
        );
        return [
            'count' => (int) $row['n'],
            'amount' => Money::fromDecimal((string) $row['amount']),
            'credit' => Money::fromDecimal((string) $row['credit']),
            'refund' => Money::fromDecimal((string) $row['refund']),
            'cost' => Money::fromDecimal((string) $row['cost']),
        ];
    }
}
