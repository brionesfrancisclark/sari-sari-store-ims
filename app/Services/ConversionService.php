<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AlreadySaved;
use App\Core\Database;
use App\Core\Money;
use DomainException;
use PDOException;

/**
 * Repack (tingi): turns units of one product into units of another, for example 1 pack of
 * cigarettes into 20 sticks, 1 sack of rice into 50 kilos, or a box of candies into pieces.
 *
 *   The source units leave at their share of its stock value (as a sale or stock out would), and
 *   exactly that value comes into the target product with its new units. The target's purchase
 *   price becomes the weighted average of what it had and what came in, so each stick or kilo then
 *   sells with its true cost. No value is created or lost: the total inventory value is unchanged.
 *
 * Both sides are written to the stock history (repack_out, repack_in), linked to the repack.
 * A mistaken repack is voided, never deleted: its units go back exactly, while they are still on hand.
 */
final class ConversionService
{
    public const PER_PAGE = 25;

    /**
     * Records a repack and returns its id.
     *
     * @throws AlreadySaved when this same form was already saved
     * @throws DomainException when it cannot be done (not enough stock, same product...)
     */
    public static function create(int $sourceId, int $sourceQty, int $targetId, int $targetQty, string $remarks, string $formToken): int
    {
        if ($sourceId === $targetId) {
            throw new DomainException('Choose two different products: the one opened and the one it is repacked into.');
        }
        if ($sourceQty <= 0 || $targetQty <= 0) {
            throw new DomainException('Both quantities must be at least 1.');
        }
        try {
            Database::pdo()->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            return Database::transaction(static function () use ($sourceId, $sourceQty, $targetId, $targetQty, $remarks, $formToken): int {
                $products = self::lockProducts([$sourceId, $targetId]);
                $saved = Database::value('SELECT id FROM conversions WHERE form_token = :token', ['token' => $formToken]);
                if ($saved !== null) {
                    throw new AlreadySaved((int) $saved);
                }
                $source = $products[$sourceId] ?? null;
                $target = $products[$targetId] ?? null;
                if ($source === null || $target === null) {
                    throw new DomainException('A product in this repack no longer exists.');
                }
                if ((int) $target['is_active'] === 0) {
                    throw new DomainException("“{$target['name']}” is archived. Restore it before repacking into it.");
                }
                if ($sourceQty > (int) $source['stock_qty']) {
                    throw new DomainException('Not enough stock: only ' . number_format((int) $source['stock_qty'])
                        . ' of “' . $source['name'] . '” on hand.');
                }

                Database::run(
                    'INSERT INTO conversions (source_product_id, source_qty, target_product_id, target_qty, value, remarks, form_token)
                     VALUES (:source, :source_qty, :target, :target_qty, 0, :remarks, :token)',
                    [
                        'source' => $sourceId,
                        'source_qty' => $sourceQty,
                        'target' => $targetId,
                        'target_qty' => $targetQty,
                        'remarks' => trim($remarks) === '' ? null : mb_substr(trim($remarks), 0, 255),
                        'token' => $formToken,
                    ]
                );
                $id = (int) Database::pdo()->lastInsertId();
                $note = conversion_number($id) . ': ' . number_format($sourceQty) . ' ' . $source['unit'] . ' “' . $source['name'] . '” → '
                    . number_format($targetQty) . ' ' . $target['unit'] . ' “' . $target['name'] . '”';
                // Both product rows are already locked (in id order), so the order of the two writes does not matter.
                $value = InventoryService::repackOut($sourceId, $sourceQty, $id, $note);
                InventoryService::repackIn($targetId, $targetQty, $value, $id, $note);
                Database::run('UPDATE conversions SET value = :value WHERE id = :id', ['value' => Money::toDecimal($value), 'id' => $id]);
                return $id;
            });
        } catch (PDOException $e) {
            if (Database::duplicateKey($e) === 'uq_conversions_form_token') {
                throw new AlreadySaved((int) Database::value('SELECT id FROM conversions WHERE form_token = :token', ['token' => $formToken]));
            }
            throw $e;
        }
    }

    /**
     * Voids a repack: the target gives back exactly the units and value it received, and the source
     * gets them back. Refused (nothing changes) when those units are no longer all on hand.
     */
    public static function void(int $id, string $reason): void
    {
        Database::pdo()->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        Database::transaction(static function () use ($id, $reason): void {
            $row = Database::row('SELECT * FROM conversions WHERE id = :id FOR UPDATE', ['id' => $id]);
            if ($row === null) {
                throw new DomainException('That repack no longer exists.');
            }
            if ($row['status'] !== 'posted') {
                throw new DomainException('This repack was already voided.');
            }
            $sourceId = (int) $row['source_product_id'];
            $targetId = (int) $row['target_product_id'];
            self::lockProducts([$sourceId, $targetId]);
            $note = 'Void of ' . conversion_number($id) . ': ' . $reason;
            $value = InventoryService::repackTakeBack($targetId, (int) $row['target_qty'], Money::fromDecimal($row['value']), $id, $note);
            InventoryService::repackIn($sourceId, (int) $row['source_qty'], $value, $id, $note);
            Database::run(
                "UPDATE conversions SET status = 'voided', voided_at = NOW(), void_reason = :reason WHERE id = :id",
                ['reason' => $reason, 'id' => $id]
            );
        });
    }

    /** Why a repack cannot be voided right now (shown before trying), or null if it can. */
    public static function voidBlocker(array $conversion): ?string
    {
        $target = Database::row('SELECT name, stock_qty, stock_value FROM products WHERE id = :id', ['id' => (int) $conversion['target_product_id']]);
        return InventoryService::takeBackProblem(
            ['name' => $target['name'], 'qty' => (int) $target['stock_qty'], 'value' => Money::fromDecimal($target['stock_value'])],
            (int) $conversion['target_qty'],
            Money::fromDecimal($conversion['value']),
            'this repack added'
        );
    }

    /** A repack with both products' names and units, or null. */
    public static function find(int $id): ?array
    {
        return Database::row(self::SELECT . ' WHERE c.id = :id', ['id' => $id]);
    }

    /**
     * Repacks, newest first, optionally of one product (as source or target).
     *
     * @return array{rows: list<array>, total: int}
     */
    public static function list(?int $productId, int $page): array
    {
        $where = $productId === null ? '1 = 1' : '(c.source_product_id = :p1 OR c.target_product_id = :p2)';
        $params = $productId === null ? [] : ['p1' => $productId, 'p2' => $productId];
        $total = (int) Database::value("SELECT COUNT(*) FROM conversions c WHERE {$where}", $params);
        $rows = Database::rows(
            self::SELECT . " WHERE {$where} ORDER BY c.id DESC LIMIT :limit OFFSET :offset",
            $params + ['limit' => self::PER_PAGE, 'offset' => ($page - 1) * self::PER_PAGE]
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * The last repack (not voided) of each product that was ever opened, so the form can suggest
     * the same again: source id => [target id, source qty, target qty].
     *
     * @return array<int, array{target: int, source_qty: int, target_qty: int}>
     */
    public static function lastBySource(): array
    {
        $last = [];
        foreach (Database::rows(
            "SELECT c.source_product_id, c.target_product_id, c.source_qty, c.target_qty
               FROM conversions c
               JOIN (SELECT source_product_id, MAX(id) AS id FROM conversions WHERE status = 'posted' GROUP BY source_product_id) l ON l.id = c.id"
        ) as $row) {
            $last[(int) $row['source_product_id']] = [
                'target' => (int) $row['target_product_id'],
                'source_qty' => (int) $row['source_qty'],
                'target_qty' => (int) $row['target_qty'],
            ];
        }
        return $last;
    }

    private const SELECT = 'SELECT c.*, sp.name AS source_name, sp.unit AS source_unit, tp.name AS target_name, tp.unit AS target_unit,
                                   tp.selling_price AS target_price
                              FROM conversions c
                              JOIN products sp ON sp.id = c.source_product_id
                              JOIN products tp ON tp.id = c.target_product_id';

    /** Locks the products in id order and returns them by id. */
    private static function lockProducts(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        $rows = Database::rows(
            'SELECT id, name, unit, stock_qty, is_active FROM products WHERE id IN (:a, :b) ORDER BY id FOR UPDATE',
            ['a' => $ids[0], 'b' => $ids[1] ?? $ids[0]]
        );
        return array_column($rows, null, 'id');
    }
}
