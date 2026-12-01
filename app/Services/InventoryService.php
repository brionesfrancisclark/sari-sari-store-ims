<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Money;
use DomainException;
use LogicException;

/**
 * The only code that changes stock. Each change locks the product row, writes one row to
 * stock_movements (the ledger) and updates the product's running totals, all inside the
 * caller's transaction, so stock and its value can never get out of step or go below zero.
 *
 * Stock value is the puhunan sitting on the shelf. Units leave at their share of that value,
 * and the last unit takes whatever remains, so rounding never piles up.
 */
final class InventoryService
{
    /** Reasons for stock out and count adjustments. */
    public const REASONS = [
        'damaged' => 'Damaged',
        'expired' => 'Expired',
        'lost' => 'Missing',
        'personal_use' => 'Personal or family use',
        'count_correction' => 'Correction (miscount or entry mistake)',
        'other' => 'Other',
    ];

    /** Labels for the ledger's movement types. */
    public const TYPES = [
        'opening' => 'Opening stock',
        'restock' => 'Stock in',
        'restock_void' => 'Stock in voided',
        'sale' => 'Sale',
        'sale_void' => 'Sale voided',
        'stock_out' => 'Stock out',
        'adjustment' => 'Stock adjustment',
        'cost_change' => 'Purchase price change',
        'sale_return' => 'Customer return',
        'repack_out' => 'Repacked (taken out)',
        'repack_in' => 'Repacked (added)',
    ];

    public const HISTORY_PER_PAGE = 50;

    /** The first stock of a new product, valued at the purchase price entered. */
    public static function recordOpening(int $productId, int $qty, int $unitCost, ?string $remarks = null): void
    {
        if ($qty <= 0) {
            throw new DomainException('Opening stock must be more than 0.');
        }
        $product = self::lock($productId);
        self::write($product, 'opening', $qty, Money::costTimesQty($unitCost, $qty), $unitCost, null, $remarks);
    }

    /**
     * Stock in: $qty units bought for $lineTotal centavos in all. The purchase price becomes the
     * weighted average of the stock already on the shelf and the new units.
     */
    public static function restock(int $productId, int $qty, int $lineTotal, int $restockItemId): void
    {
        if ($qty <= 0 || $lineTotal < 0) {
            throw new DomainException('A stock-in needs a quantity above 0 and a cost of 0 or more.');
        }
        $product = self::lock($productId);
        $averageCost = Money::mulDiv($product['value'] + $lineTotal, 100, $product['qty'] + $qty);
        self::write($product, 'restock', $qty, $lineTotal, $averageCost, null, null, $restockItemId);
    }

    /**
     * Undoes one stock-in line: takes back exactly the units and the amount it added. Refused when
     * those units are no longer all on hand (some were sold or removed) or their value was changed
     * since, because then an exact undo is impossible; Stock out handles those cases.
     */
    public static function voidRestock(int $productId, int $qty, int $lineTotal, int $restockItemId, string $reason): void
    {
        $product = self::lock($productId);
        $problem = self::restockVoidProblem($product, $qty, $lineTotal);
        if ($problem !== null) {
            throw new DomainException($problem);
        }
        $qtyAfter = $product['qty'] - $qty;
        // Emptying the shelf takes all of its remaining value (it can differ from the line total only by rounding).
        $valueChange = $qtyAfter === 0 ? -$product['value'] : -$lineTotal;
        $averageCost = $qtyAfter > 0 ? Money::mulDiv($product['value'] + $valueChange, 100, $qtyAfter) : null;
        self::write($product, 'restock_void', -$qty, $valueChange, $averageCost, null, $reason, $restockItemId);
    }

    /**
     * Why a stock-in line cannot be undone now, or null if it can.
     *
     * @param array{name: string, qty: int, value: int} $product current stock of the product
     */
    public static function restockVoidProblem(array $product, int $qty, int $lineTotal): ?string
    {
        if ($qty > $product['qty']) {
            return "“{$product['name']}”: only " . number_format($product['qty']) . ' in stock, but this stock-in added '
                . number_format($qty) . '. Some were already sold or removed, so it cannot be voided. Use Stock out to correct the stock instead.';
        }
        $valueAfter = $product['value'] - $lineTotal;
        $emptiesShelf = $qty === $product['qty'];
        // When the shelf ends up empty, a difference of a centavo or so per unit is only rounding.
        $valueChangedSince = $emptiesShelf ? abs($valueAfter) > max(1, $qty) : $valueAfter < 0;
        if ($valueChangedSince) {
            return "“{$product['name']}”: the value of its stock changed after this stock-in (a purchase price change), "
                . 'so it cannot be voided exactly. Use Stock out to correct the stock instead.';
        }
        return null;
    }

    /**
     * A sale of $qty units. They leave at their share of the stock value: that is the cost of
     * goods sold for the line. $saveLine receives that cost (centavos), saves the sale line with
     * it, and returns the line's id, which the ledger row links to. Refuses to sell more than
     * the stock on hand.
     *
     * @param callable(int): int $saveLine
     */
    public static function sell(int $productId, int $qty, callable $saveLine): void
    {
        if ($qty <= 0) {
            throw new DomainException('The quantity sold must be at least 1.');
        }
        $product = self::lock($productId);
        $cost = self::valueLeaving($product, $qty);
        $saleItemId = $saveLine($cost);
        self::write($product, 'sale', -$qty, -$cost, null, null, null, null, $saleItemId);
    }

    /**
     * Undoes one sale line: its units come back at exactly the cost they left with, and the
     * purchase price becomes the weighted average again.
     */
    public static function voidSale(int $productId, int $qty, int $lineCost, int $saleItemId, string $reason): void
    {
        $product = self::lock($productId);
        $averageCost = Money::mulDiv($product['value'] + $lineCost, 100, $product['qty'] + $qty);
        self::write($product, 'sale_void', $qty, $lineCost, $averageCost, null, $reason, null, $saleItemId);
    }

    /**
     * A customer return of $qty units that left in a sale for $cost (their share of the sale line's
     * saved cost). They come back at exactly that cost, and the purchase price becomes the weighted
     * average again. Damaged units ($resalable false) then leave again at once as a "damaged" stock
     * out at that same cost, so the loss shows in the stock losses and the purchase price is as before.
     */
    public static function saleReturn(int $productId, int $qty, int $cost, int $returnItemId, bool $resalable, string $remarks): void
    {
        if ($qty <= 0 || $cost < 0) {
            throw new DomainException('A return needs a quantity above 0.');
        }
        $product = self::lock($productId);
        $averageCost = Money::mulDiv($product['value'] + $cost, 100, $product['qty'] + $qty);
        self::write($product, 'sale_return', $qty, $cost, $averageCost, null, $remarks, saleReturnItemId: $returnItemId);
        if (!$resalable) {
            $after = self::lock($productId);
            self::write($after, 'stock_out', -$qty, -$cost, $product['cost'], 'damaged', $remarks . ' · not resalable', saleReturnItemId: $returnItemId);
        }
    }

    /**
     * Repack: $qty units of $productId leave at their share of the stock value. Returns that value
     * (centavos), which repackIn() adds to the other product.
     */
    public static function repackOut(int $productId, int $qty, int $conversionId, string $remarks): int
    {
        if ($qty <= 0) {
            throw new DomainException('The quantity to repack must be at least 1.');
        }
        $product = self::lock($productId);
        $value = self::valueLeaving($product, $qty);
        self::write($product, 'repack_out', -$qty, -$value, null, null, $remarks, conversionId: $conversionId);
        return $value;
    }

    /** Repack: $qty units of $productId come in worth $value in all; the purchase price becomes the weighted average. */
    public static function repackIn(int $productId, int $qty, int $value, int $conversionId, string $remarks): void
    {
        if ($qty <= 0 || $value < 0) {
            throw new DomainException('A repack needs a quantity above 0.');
        }
        $product = self::lock($productId);
        $averageCost = Money::mulDiv($product['value'] + $value, 100, $product['qty'] + $qty);
        self::write($product, 'repack_in', $qty, $value, $averageCost, null, $remarks, conversionId: $conversionId);
    }

    /**
     * Undoing a repack: takes exactly $qty units worth $value back out of $productId (the product
     * that received them). When that empties the shelf, it takes all of its remaining value (it can
     * differ from $value only by rounding). Returns the value taken out.
     */
    public static function repackTakeBack(int $productId, int $qty, int $value, int $conversionId, string $remarks): int
    {
        $product = self::lock($productId);
        $problem = self::takeBackProblem($product, $qty, $value, 'this repack added');
        if ($problem !== null) {
            throw new DomainException($problem);
        }
        $qtyAfter = $product['qty'] - $qty;
        $valueChange = $qtyAfter === 0 ? -$product['value'] : -$value;
        $averageCost = $qtyAfter > 0 ? Money::mulDiv($product['value'] + $valueChange, 100, $qtyAfter) : null;
        self::write($product, 'repack_out', -$qty, $valueChange, $averageCost, null, $remarks, conversionId: $conversionId);
        return -$valueChange;
    }

    /**
     * Why $qty units worth $value can no longer be taken back out of a product exactly, or null.
     * $what names what added them, e.g. "this stock-in added".
     *
     * @param array{name: string, qty: int, value: int} $product current stock of the product
     */
    public static function takeBackProblem(array $product, int $qty, int $value, string $what): ?string
    {
        if ($qty > $product['qty']) {
            return "“{$product['name']}”: only " . number_format($product['qty']) . " in stock, but {$what} "
                . number_format($qty) . '. Some were already sold or removed, so it cannot be voided.';
        }
        $valueAfter = $product['value'] - $value;
        // When the shelf ends up empty, a difference of a centavo or so per unit is only rounding.
        $changedSince = $qty === $product['qty'] ? abs($valueAfter) > max(1, $qty) : $valueAfter < 0;
        if ($changedSince) {
            return "“{$product['name']}”: the value of its stock changed since (a purchase price change), so it cannot be voided exactly.";
        }
        return null;
    }

    /** Stock out: removes $qty units for a reason (damaged, expired, missing...). They leave at their share of the stock value. */
    public static function stockOut(int $productId, int $qty, string $reason, ?string $remarks = null): void
    {
        self::checkReason($reason);
        if ($qty <= 0) {
            throw new DomainException('The quantity to remove must be at least 1.');
        }
        $product = self::lock($productId);
        self::write($product, 'stock_out', -$qty, -self::valueLeaving($product, $qty), null, $reason, $remarks);
    }

    /**
     * Count adjustment: sets the stock to the quantity physically counted. $expected is the system
     * stock the admin saw; if the stock moved since (a sale, say), the adjustment is refused with
     * StaleStock, so it can never undo that movement. Returns the difference recorded: 0 means
     * the count matched and nothing was recorded. Added units are valued at the purchase price.
     */
    public static function adjustCount(int $productId, int $counted, int $expected, string $reason, ?string $remarks = null): int
    {
        self::checkReason($reason);
        if ($counted < 0) {
            throw new DomainException('The counted quantity cannot be negative.');
        }
        $product = self::lock($productId);
        if ($product['qty'] !== $expected) {
            throw new StaleStock($product['qty']);
        }
        $difference = $counted - $product['qty'];
        if ($difference === 0) {
            return 0;
        }
        $valueChange = $difference > 0
            ? Money::costTimesQty($product['cost'], $difference)
            : -self::valueLeaving($product, -$difference);
        self::write($product, 'adjustment', $difference, $valueChange, null, $reason, $remarks);
        return $difference;
    }

    /**
     * Sets a new purchase price per unit. The stock on hand is revalued at the new price and the
     * difference is written to the ledger. Past sales keep the cost saved with them.
     */
    public static function changeCost(int $productId, int $newCost): void
    {
        if ($newCost < 0) {
            throw new DomainException('The purchase price cannot be negative.');
        }
        $product = self::lock($productId);
        if ($newCost === $product['cost']) {
            return;
        }
        $valueChange = Money::costTimesQty($newCost, $product['qty']) - $product['value'];
        if ($valueChange === 0) {
            // No stock (or a change too small to move the value by a centavo): only the price changes.
            Database::run('UPDATE products SET cost_price = :cost WHERE id = :id', [
                'cost' => Money::toDecimal($newCost, Money::COST_DECIMALS),
                'id' => $product['id'],
            ]);
            return;
        }
        $remarks = 'Purchase price ' . Money::formatCost($product['cost']) . ' → ' . Money::formatCost($newCost);
        self::write($product, 'cost_change', 0, $valueChange, $newCost, null, $remarks);
    }

    /**
     * The stock history, newest first, with what each movement came from.
     *
     * @param array{product: ?int, type: ?string, from: ?string, to: ?string, conversion?: ?int} $filters dates as YYYY-MM-DD
     * @return array{rows: list<array>, total: int}
     */
    public static function history(array $filters, int $page): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($filters['product'] !== null) {
            $where[] = 'm.product_id = :product';
            $params['product'] = $filters['product'];
        }
        if ($filters['type'] !== null) {
            $where[] = 'm.type = :type';
            $params['type'] = $filters['type'];
        }
        if (($filters['conversion'] ?? null) !== null) {
            $where[] = 'm.conversion_id = :conversion';
            $params['conversion'] = $filters['conversion'];
        }
        if ($filters['from'] !== null) {
            $where[] = 'm.created_at >= :from';
            $params['from'] = $filters['from'] . ' 00:00:00';
        }
        if ($filters['to'] !== null) {
            $where[] = 'm.created_at < :to + INTERVAL 1 DAY';
            $params['to'] = $filters['to'] . ' 00:00:00';
        }
        $whereSql = implode(' AND ', $where);

        $total = (int) Database::value("SELECT COUNT(*) FROM stock_movements m WHERE {$whereSql}", $params);
        // The page of movements is picked first (newest first, by id), then only those rows are joined
        // to what they came from: joining first made MariaDB sort the whole ledger for every page.
        $rows = Database::rows(
            "SELECT m.*, p.name AS product_name, p.unit,
                    r.id AS restock_id, r.supplier, r.reference_no, r.purchased_on, si.sale_id,
                    sa.type AS sale_type, cu.name AS customer_name,
                    sr.id AS return_id, sr.sale_id AS return_sale_id, rsa.type AS return_sale_type,
                    cv.id AS conversion_id, cv.status AS conversion_status,
                    IF(cv.source_product_id = m.product_id, tp.name, sp.name) AS conversion_other,
                    IF(cv.source_product_id = m.product_id, cv.target_qty, cv.source_qty) AS conversion_other_qty
               FROM (SELECT m.id FROM stock_movements m WHERE {$whereSql} ORDER BY m.id DESC LIMIT :limit OFFSET :offset) page
               JOIN stock_movements m ON m.id = page.id
               JOIN products p ON p.id = m.product_id
               LEFT JOIN restock_items ri ON ri.id = m.restock_item_id
               LEFT JOIN restocks r ON r.id = ri.restock_id
               LEFT JOIN sale_items si ON si.id = m.sale_item_id
               LEFT JOIN sales sa ON sa.id = si.sale_id
               LEFT JOIN customers cu ON cu.id = sa.customer_id
               LEFT JOIN sale_return_items sri ON sri.id = m.sale_return_item_id
               LEFT JOIN sale_returns sr ON sr.id = sri.return_id
               LEFT JOIN sales rsa ON rsa.id = sr.sale_id
               LEFT JOIN conversions cv ON cv.id = m.conversion_id
               LEFT JOIN products sp ON sp.id = cv.source_product_id
               LEFT JOIN products tp ON tp.id = cv.target_product_id
              ORDER BY m.id DESC",
            $params + ['limit' => self::HISTORY_PER_PAGE, 'offset' => ($page - 1) * self::HISTORY_PER_PAGE]
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /** The share of the stock value that leaves with $qty units. Refuses to go below zero stock. */
    private static function valueLeaving(array $product, int $qty): int
    {
        if ($qty > $product['qty']) {
            throw new DomainException('Not enough stock: only ' . number_format($product['qty'])
                . ' of “' . $product['name'] . '” on hand.');
        }
        return $qty === $product['qty'] ? $product['value'] : Money::mulDiv($product['value'], $qty, $product['qty']);
    }

    private static function checkReason(string $reason): void
    {
        if (!isset(self::REASONS[$reason])) {
            throw new DomainException('Choose a reason.');
        }
    }

    /** @return array{id: int, name: string, qty: int, value: int, cost: int} */
    private static function lock(int $productId): array
    {
        Database::requireTransaction();
        $row = Database::row(
            'SELECT id, name, stock_qty, stock_value, cost_price FROM products WHERE id = :id FOR UPDATE',
            ['id' => $productId]
        );
        if ($row === null) {
            throw new DomainException('Product not found.');
        }
        return [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'qty' => (int) $row['stock_qty'],
            'value' => Money::fromDecimal($row['stock_value']),
            'cost' => Money::fromDecimal($row['cost_price'], Money::COST_DECIMALS),
        ];
    }

    /** Writes the ledger row and the product's new totals. $newCost is given when the price per unit changes. */
    private static function write(
        array $product,
        string $type,
        int $qtyChange,
        int $valueChange,
        ?int $newCost,
        ?string $reason,
        ?string $remarks,
        ?int $restockItemId = null,
        ?int $saleItemId = null,
        ?int $saleReturnItemId = null,
        ?int $conversionId = null,
    ): void {
        $qtyAfter = $product['qty'] + $qtyChange;
        $valueAfter = $product['value'] + $valueChange;
        if ($qtyAfter < 0) {
            throw new DomainException('Not enough stock: only ' . number_format($product['qty']) . ' on hand.');
        }
        if ($valueAfter < 0 || ($qtyAfter === 0 && $valueAfter !== 0)) {
            throw new LogicException("Stock value for product {$product['id']} would no longer match its quantity.");
        }

        Database::run(
            'INSERT INTO stock_movements
                    (product_id, type, qty_change, value_change, qty_after, value_after, reason, remarks, restock_item_id, sale_item_id,
                     sale_return_item_id, conversion_id)
             VALUES (:product, :type, :qty_change, :value_change, :qty_after, :value_after, :reason, :remarks, :restock_item, :sale_item,
                     :sale_return_item, :conversion)',
            [
                'product' => $product['id'],
                'type' => $type,
                'qty_change' => $qtyChange,
                'value_change' => Money::toDecimal($valueChange),
                'qty_after' => $qtyAfter,
                'value_after' => Money::toDecimal($valueAfter),
                'reason' => $reason,
                'remarks' => $remarks === null || $remarks === '' ? null : mb_substr($remarks, 0, 255),
                'restock_item' => $restockItemId,
                'sale_item' => $saleItemId,
                'sale_return_item' => $saleReturnItemId,
                'conversion' => $conversionId,
            ]
        );
        Database::run(
            'UPDATE products SET stock_qty = :qty, stock_value = :value, cost_price = :cost WHERE id = :id',
            [
                'qty' => $qtyAfter,
                'value' => Money::toDecimal($valueAfter),
                'cost' => Money::toDecimal($newCost ?? $product['cost'], Money::COST_DECIMALS),
                'id' => $product['id'],
            ]
        );
    }
}
