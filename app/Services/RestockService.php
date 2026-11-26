<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AlreadySaved;
use App\Core\Database;
use App\Core\Money;
use DomainException;
use PDOException;

/**
 * Stock in ("restocks"): one buying trip or delivery with one or more lines. Saving one updates
 * every product's stock and purchase price through InventoryService, all in one transaction.
 */
final class RestockService
{
    public const MAX_LINES = 100;
    public const PER_PAGE = 25;
    public const STATUSES = ['all' => 'All stock-ins', 'posted' => 'Recorded', 'voided' => 'Voided'];

    /**
     * Records a stock-in. All lines are saved together, or none are.
     *
     * @param array{purchased_on: string, supplier: string, reference_no: string, remarks: string, form_token: string} $header
     * @param list<array{product_id: int, quantity: int, line_total: int}> $lines line_total in centavos
     * @return int the new stock-in's number
     * @throws AlreadySaved when this same form was already saved (double-click, refresh)
     */
    public static function create(array $header, array $lines): int
    {
        if ($lines === []) {
            throw new DomainException('Add at least one item.');
        }
        if (count($lines) > self::MAX_LINES) {
            throw new DomainException('A stock-in can have at most ' . self::MAX_LINES . ' items. Split it into two.');
        }
        try {
            return Database::transaction(static function () use ($header, $lines): int {
                self::lockProducts(array_column($lines, 'product_id'), requireActive: true);

                Database::run(
                    'INSERT INTO restocks (supplier, reference_no, purchased_on, total_cost, remarks, form_token)
                     VALUES (:supplier, :reference_no, :purchased_on, :total_cost, :remarks, :form_token)',
                    [
                        'supplier' => $header['supplier'] === '' ? null : $header['supplier'],
                        'reference_no' => $header['reference_no'] === '' ? null : $header['reference_no'],
                        'purchased_on' => $header['purchased_on'],
                        'total_cost' => Money::toDecimal(array_sum(array_column($lines, 'line_total'))),
                        'remarks' => $header['remarks'] === '' ? null : $header['remarks'],
                        'form_token' => $header['form_token'],
                    ]
                );
                $restockId = (int) Database::pdo()->lastInsertId();

                foreach ($lines as $line) {
                    Database::run(
                        'INSERT INTO restock_items (restock_id, product_id, quantity, line_total, unit_cost)
                         VALUES (:restock_id, :product_id, :quantity, :line_total, :unit_cost)',
                        [
                            'restock_id' => $restockId,
                            'product_id' => $line['product_id'],
                            'quantity' => $line['quantity'],
                            'line_total' => Money::toDecimal($line['line_total']),
                            'unit_cost' => Money::toDecimal(Money::mulDiv($line['line_total'], 100, $line['quantity']), Money::COST_DECIMALS),
                        ]
                    );
                    $itemId = (int) Database::pdo()->lastInsertId();
                    InventoryService::restock($line['product_id'], $line['quantity'], $line['line_total'], $itemId);
                }
                return $restockId;
            });
        } catch (PDOException $e) {
            if (Database::duplicateKey($e) === 'uq_restocks_form_token') {
                throw new AlreadySaved((int) Database::value(
                    'SELECT id FROM restocks WHERE form_token = :token',
                    ['token' => $header['form_token']]
                ));
            }
            throw $e;
        }
    }

    /**
     * Voids a stock-in: takes back exactly what each line added, and keeps the record marked as voided.
     * Refused (nothing changes) if any line can no longer be undone exactly.
     */
    public static function void(int $id, string $reason): void
    {
        Database::transaction(static function () use ($id, $reason): void {
            $restock = Database::row('SELECT id, status FROM restocks WHERE id = :id FOR UPDATE', ['id' => $id]);
            if ($restock === null) {
                throw new DomainException('That stock-in no longer exists.');
            }
            if ($restock['status'] !== 'posted') {
                throw new DomainException('This stock-in was already voided.');
            }
            $items = Database::rows(
                'SELECT id, product_id, quantity, line_total FROM restock_items WHERE restock_id = :id ORDER BY product_id, id',
                ['id' => $id]
            );
            self::lockProducts(array_map('intval', array_column($items, 'product_id')), requireActive: false);
            foreach ($items as $item) {
                InventoryService::voidRestock(
                    (int) $item['product_id'],
                    (int) $item['quantity'],
                    Money::fromDecimal($item['line_total']),
                    (int) $item['id'],
                    $reason
                );
            }
            Database::run(
                "UPDATE restocks SET status = 'voided', voided_at = NOW(), void_reason = :reason WHERE id = :id",
                ['reason' => $reason, 'id' => $id]
            );
        });
    }

    /** Why a stock-in cannot be voided right now (shown before trying), or null if it can. */
    public static function voidBlocker(int $id): ?string
    {
        $rows = Database::rows(
            'SELECT p.name, p.stock_qty, p.stock_value, SUM(ri.quantity) AS quantity, SUM(ri.line_total) AS line_total
               FROM restock_items ri JOIN products p ON p.id = ri.product_id
              WHERE ri.restock_id = :id
              GROUP BY p.id, p.name, p.stock_qty, p.stock_value',
            ['id' => $id]
        );
        foreach ($rows as $row) {
            $problem = InventoryService::restockVoidProblem(
                ['name' => $row['name'], 'qty' => (int) $row['stock_qty'], 'value' => Money::fromDecimal($row['stock_value'])],
                (int) $row['quantity'],
                Money::fromDecimal($row['line_total'])
            );
            if ($problem !== null) {
                return $problem;
            }
        }
        return null;
    }

    public static function find(int $id): ?array
    {
        return Database::row('SELECT * FROM restocks WHERE id = :id', ['id' => $id]);
    }

    /** The lines of a stock-in, with each product's name and unit. */
    public static function items(int $id): array
    {
        return Database::rows(
            'SELECT ri.*, p.name AS product_name, p.unit
               FROM restock_items ri JOIN products p ON p.id = ri.product_id
              WHERE ri.restock_id = :id
              ORDER BY ri.id',
            ['id' => $id]
        );
    }

    /** @return array{rows: list<array>, total: int} stock-ins, newest first */
    /**
     * Stock-ins matching the filters, newest purchase first, one page at a time.
     * q finds a stock-in number ("12" or "#12"), a supplier, a receipt number, notes or a product
     * (name or barcode); from/to are purchase dates.
     *
     * @param array{q?: string, status?: string, from?: ?string, to?: ?string} $filters
     * @return array{rows: list<array>, total: int}
     */
    public static function list(array $filters, int $page): array
    {
        [$where, $params] = self::listWhere($filters);
        $total = (int) Database::value("SELECT COUNT(*) FROM restocks r WHERE {$where}", $params);
        $rows = Database::rows(
            "SELECT r.*, (SELECT COUNT(*) FROM restock_items ri WHERE ri.restock_id = r.id) AS item_count
               FROM restocks r
              WHERE {$where}
              ORDER BY r.purchased_on DESC, r.id DESC
              LIMIT :limit OFFSET :offset",
            $params + ['limit' => self::PER_PAGE, 'offset' => ($page - 1) * self::PER_PAGE]
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /** @return array{0: string, 1: array} the WHERE clause for list() and its values */
    private static function listWhere(array $filters): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (in_array($filters['status'] ?? 'all', ['posted', 'voided'], true)) {
            $where[] = 'r.status = :status';
            $params['status'] = $filters['status'];
        }
        if (($filters['from'] ?? null) !== null) {
            $where[] = 'r.purchased_on >= :from';
            $params['from'] = $filters['from'];
        }
        if (($filters['to'] ?? null) !== null) {
            $where[] = 'r.purchased_on <= :to';
            $params['to'] = $filters['to'];
        }
        $q = trim($filters['q'] ?? '');
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $text = '(r.supplier LIKE :supplier OR r.reference_no LIKE :reference OR r.remarks LIKE :remarks
                      OR EXISTS (SELECT 1 FROM restock_items ri JOIN products p ON p.id = ri.product_id
                                  WHERE ri.restock_id = r.id AND (p.name LIKE :product OR p.barcode = :barcode)))';
            $params += ['supplier' => $like, 'reference' => $like, 'remarks' => $like, 'product' => $like, 'barcode' => $q];
            if (preg_match('/^#?(\d{1,9})$/', $q, $m) === 1) {
                $text = "(r.id = :id OR {$text})";
                $params['id'] = (int) $m[1];
            }
            $where[] = $text;
        }
        return [implode(' AND ', $where), $params];
    }

    /** Suppliers used before, most recent first, for suggestions in the form. */
    public static function suppliers(): array
    {
        return array_column(Database::rows(
            'SELECT supplier, MAX(id) AS latest FROM restocks WHERE supplier IS NOT NULL
              GROUP BY supplier ORDER BY latest DESC LIMIT 30'
        ), 'supplier');
    }

    /** Locks the products, in id order so two saves can never wait on each other in a circle. */
    private static function lockProducts(array $productIds, bool $requireActive): void
    {
        $ids = array_values(array_unique(array_map('intval', $productIds)));
        sort($ids);
        $params = [];
        foreach ($ids as $i => $productId) {
            $params['p' . $i] = $productId;
        }
        $placeholders = implode(', ', array_map(static fn (string $key): string => ':' . $key, array_keys($params)));
        $rows = Database::rows(
            "SELECT id, name, is_active FROM products WHERE id IN ({$placeholders}) ORDER BY id FOR UPDATE",
            $params
        );
        if (count($rows) !== count($ids)) {
            throw new DomainException('A product in this stock-in no longer exists.');
        }
        foreach ($rows as $row) {
            if ($requireActive && (int) $row['is_active'] === 0) {
                throw new DomainException("“{$row['name']}” is archived. Restore it before adding stock.");
            }
        }
    }
}
