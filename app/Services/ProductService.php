<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\ChangedElsewhere;
use App\Core\Database;
use App\Core\FieldError;
use App\Core\Money;
use DomainException;
use PDOException;

final class ProductService
{
    public const NAME_MAX = 120;
    public const PER_PAGE = 25;
    /** Suggested selling units. Any other short word can be typed too. */
    public const UNITS = ['piece', 'pack', 'sachet', 'bottle', 'can', 'box', 'bag', 'bar', 'cup', 'jar', 'pouch', 'stick'];
    public const STATUSES = ['active' => 'All active', 'low' => 'Low stock', 'out' => 'Out of stock', 'archived' => 'Archived'];

    /**
     * Products matching the filters, one page at a time, by name.
     *
     * @param array{q: string, category: ?int, status: string} $filters
     * @return array{rows: list<array>, total: int}
     */
    public static function search(array $filters, int $page): array
    {
        $where = [match ($filters['status']) {
            'archived' => 'p.is_active = 0',
            'low' => 'p.is_active = 1 AND p.stock_qty > 0 AND p.stock_qty <= p.reorder_level',
            'out' => 'p.is_active = 1 AND p.stock_qty = 0',
            default => 'p.is_active = 1',
        }];
        $params = [];
        if ($filters['category'] !== null) {
            $where[] = 'p.category_id = :category';
            $params['category'] = $filters['category'];
        }
        if ($filters['q'] !== '') {
            $where[] = '(p.name LIKE :name OR p.barcode = :barcode OR p.brand LIKE :brand OR p.variant LIKE :variant)';
            $params['name'] = $params['brand'] = $params['variant'] = '%' . addcslashes($filters['q'], '%_\\') . '%';
            $params['barcode'] = $filters['q'];
        }
        $whereSql = implode(' AND ', $where);

        $total = (int) Database::value("SELECT COUNT(*) FROM products p WHERE {$whereSql}", $params);
        $rows = Database::rows(
            "SELECT p.*, c.name AS category_name
               FROM products p JOIN categories c ON c.id = p.category_id
              WHERE {$whereSql}
              ORDER BY p.name
              LIMIT :limit OFFSET :offset",
            $params + ['limit' => self::PER_PAGE, 'offset' => ($page - 1) * self::PER_PAGE]
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Counts of products: active ones by stock status (low = more than 0 but at or below the
     * low-stock level, out = none left), and archived ones.
     *
     * @return array{active: int, low: int, out: int, archived: int}
     */
    public static function stockSummary(): array
    {
        $row = Database::row(
            'SELECT COALESCE(SUM(is_active = 1), 0) AS active,
                    COALESCE(SUM(is_active = 1 AND stock_qty > 0 AND stock_qty <= reorder_level), 0) AS low,
                    COALESCE(SUM(is_active = 1 AND stock_qty = 0), 0) AS out_of_stock,
                    COALESCE(SUM(is_active = 0), 0) AS archived
               FROM products'
        );
        return [
            'active' => (int) $row['active'],
            'low' => (int) $row['low'],
            'out' => (int) $row['out_of_stock'],
            'archived' => (int) $row['archived'],
        ];
    }

    public static function find(int $id): ?array
    {
        return Database::row(
            'SELECT p.*, c.name AS category_name
               FROM products p JOIN categories c ON c.id = p.category_id
              WHERE p.id = :id',
            ['id' => $id]
        );
    }

    /**
     * Money figures for showing a product, all in whole units (see Money): cost and profit per
     * unit in ten-thousandths of a peso, the rest in centavos. Margin is a percent of the price.
     */
    public static function figures(array $product): array
    {
        $cost = Money::fromDecimal($product['cost_price'], Money::COST_DECIMALS);
        $price = Money::fromDecimal($product['selling_price']);
        $profit = $price * 100 - $cost;
        return [
            'cost' => $cost,
            'price' => $price,
            'profit' => $profit,
            'margin' => $price > 0 ? round($profit / ($price * 100) * 100, 1) : null,
            'stock_value' => Money::fromDecimal($product['stock_value']),
            'potential_sales' => $price * (int) $product['stock_qty'],
        ];
    }

    /**
     * Adds a product. Stock above 0 is recorded as its opening stock at the purchase price.
     *
     * @param array $data validated values: name, category_id, unit, barcode, selling_price (centavos),
     *                    cost_price (ten-thousandths of a peso), stock, reorder_level, image_path, image_url
     */
    public static function create(array $data): int
    {
        try {
            return Database::transaction(static function () use ($data): int {
                Database::run(
                    'INSERT INTO products (category_id, name, brand, variant, barcode, image_path, image_url, unit, selling_price, reorder_level, cost_price)
                     VALUES (:category_id, :name, :brand, :variant, :barcode, :image_path, :image_url, :unit, :selling_price, :reorder_level, :cost_price)',
                    self::detailParams($data) + ['cost_price' => Money::toDecimal($data['cost_price'], Money::COST_DECIMALS)]
                );
                $id = (int) Database::pdo()->lastInsertId();
                if ($data['stock'] > 0) {
                    InventoryService::recordOpening($id, $data['stock'], $data['cost_price']);
                }
                return $id;
            });
        } catch (PDOException $e) {
            throw self::friendly($e);
        }
    }

    /**
     * Saves changes to a product's details and prices. Stock is never changed here: that only
     * happens through stock in, stock out, adjustments and sales, so every change is recorded.
     *
     * The purchase price changes only when the admin changed that field, that is, when it differs
     * from $original['cost_price'] (the value the form was opened with).
     *
     * @param array{cost_price: int} $original
     */
    public static function update(int $id, array $data, array $original): void
    {
        try {
            Database::transaction(static function () use ($id, $data, $original): void {
                $current = Database::row('SELECT * FROM products WHERE id = :id FOR UPDATE', ['id' => $id]);
                if ($current === null) {
                    throw new DomainException('That product no longer exists.');
                }
                // $original['version'] is editVersion() of the product when the form was opened.
                if (isset($original['version']) && !hash_equals(self::editVersion($current), $original['version'])) {
                    throw new ChangedElsewhere('This product was changed on another device (or in another tab) after you opened '
                        . 'this form, so your changes were not saved. The form now shows the current details: make your changes again.');
                }
                Database::run(
                    'UPDATE products
                        SET category_id = :category_id, name = :name, brand = :brand, variant = :variant, barcode = :barcode, image_path = :image_path,
                            image_url = :image_url, unit = :unit, selling_price = :selling_price,
                            reorder_level = :reorder_level, updated_at = NOW()
                      WHERE id = :id',
                    self::detailParams($data) + ['id' => $id]
                );

                if ($data['cost_price'] !== $original['cost_price']) {
                    InventoryService::changeCost($id, $data['cost_price']);
                }
            });
        } catch (PDOException $e) {
            throw self::friendly($e);
        }
    }

    /**
     * A fingerprint of the details the edit form changes (not the purchase price: restocks change it,
     * and the form keeps a price it did not change, see update()). The form sends back the fingerprint
     * it was opened with, so a save from an old form cannot undo a change made since.
     *
     * @param array<string, mixed> $product a products row
     */
    public static function editVersion(array $product): string
    {
        $fields = [];
        foreach (['category_id', 'name', 'brand', 'variant', 'barcode', 'image_path', 'image_url', 'unit', 'selling_price', 'reorder_level'] as $key) {
            $fields[] = (string) ($product[$key] ?? '');
        }
        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
    }

    /** Archived products are hidden from the product list and stock alerts; their history is kept. */
    public static function setActive(int $id, bool $active): void
    {
        Database::run(
            'UPDATE products SET is_active = :active, updated_at = NOW() WHERE id = :id',
            ['active' => $active ? 1 : 0, 'id' => $id]
        );
    }

    /** Why a product cannot be deleted, or null when it can be. */
    public static function deleteBlocker(int $id): ?string
    {
        $records = (int) Database::value('SELECT COUNT(*) FROM stock_movements WHERE product_id = :id', ['id' => $id]);
        return $records > 0
            ? 'This product has stock history, so it cannot be deleted (the history is kept). '
                . 'Archive it instead: it will be hidden from the product list.'
            : null;
    }

    /**
     * Deletes a product that never had any stock recorded (one added by mistake, say). Returns its
     * uploaded image so the caller can remove the file once the delete is saved.
     */
    public static function delete(int $id): ?string
    {
        return Database::transaction(static function () use ($id): ?string {
            $product = Database::row('SELECT image_path FROM products WHERE id = :id FOR UPDATE', ['id' => $id]);
            if ($product === null) {
                throw new DomainException('That product no longer exists.');
            }
            $blocker = self::deleteBlocker($id);
            if ($blocker !== null) {
                throw new DomainException($blocker);
            }
            Database::run('DELETE FROM products WHERE id = :id', ['id' => $id]);
            return $product['image_path'];
        });
    }

    /** A product by its exact name (letter case ignored) or barcode, as typed in a product field. */
    public static function findByNameOrBarcode(string $text): ?array
    {
        return Database::row(
            'SELECT * FROM products WHERE name = :name OR barcode = :barcode ORDER BY name = :preferName DESC LIMIT 1',
            ['name' => $text, 'barcode' => $text, 'preferName' => $text]
        );
    }

    /**
     * Active products for the sale screen, by name: price in centavos, stock, category and image.
     *
     * @return list<array{id: int, name: string, barcode: ?string, unit: string, price: int, stock: int, category: int, image: ?string}>
     */
    public static function posData(): array
    {
        $rows = Database::rows(
            'SELECT id, name, brand, variant, barcode, unit, selling_price, stock_qty, category_id, image_path, image_url
               FROM products WHERE is_active = 1 ORDER BY name'
        );
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'barcode' => $row['barcode'],
            'brand' => trim(($row['brand'] ?? '') . ' ' . ($row['variant'] ?? '')),
            'unit' => $row['unit'],
            'price' => Money::fromDecimal($row['selling_price']),
            'stock' => (int) $row['stock_qty'],
            'category' => (int) $row['category_id'],
            'image' => $row['image_path'] !== null || $row['image_url'] !== null ? ProductImages::src($row) : null,
        ], $rows);
    }

    /**
     * Products for the product picker on the stock forms: name, barcode, unit, stock and purchase price.
     *
     * @return list<array{id: int, name: string, barcode: ?string, unit: string, stock: int, cost: string, active: bool}>
     */
    public static function pickerData(bool $activeOnly): array
    {
        $rows = Database::rows(
            'SELECT id, name, barcode, unit, stock_qty, cost_price, is_active FROM products'
            . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY name'
        );
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'barcode' => $row['barcode'],
            'unit' => $row['unit'],
            'stock' => (int) $row['stock_qty'],
            'cost' => Money::costInput(Money::fromDecimal($row['cost_price'], Money::COST_DECIMALS)),
            'active' => (int) $row['is_active'] === 1,
        ], $rows);
    }

    private static function detailParams(array $data): array
    {
        return [
            'category_id' => $data['category_id'],
            'name' => $data['name'],
            'brand' => ($data['brand'] ?? '') === '' ? null : $data['brand'],
            'variant' => ($data['variant'] ?? '') === '' ? null : $data['variant'],
            'barcode' => $data['barcode'] === '' ? null : $data['barcode'],
            'image_path' => $data['image_path'],
            'image_url' => $data['image_url'],
            'unit' => $data['unit'],
            'selling_price' => Money::toDecimal($data['selling_price']),
            'reorder_level' => $data['reorder_level'],
        ];
    }

    private static function friendly(PDOException $e): FieldError|PDOException
    {
        return match (Database::duplicateKey($e)) {
            'uq_products_name' => new FieldError('name', 'A product with this name already exists.'),
            'uq_products_barcode' => new FieldError('barcode', 'Another product already has this barcode.'),
            default => $e,
        };
    }
}
