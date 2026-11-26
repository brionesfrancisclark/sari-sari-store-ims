<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use DomainException;
use PDOException;

final class CategoryService
{
    public const NAME_MAX = 50;

    /**
     * Products in the category with this name are cigarettes: they also have a brand (required) and
     * a variant (optional), and their unit is their packaging, one of CIGARETTE_PACKAGING.
     */
    public const CIGARETTES = 'Cigarettes';
    public const CIGARETTE_PACKAGING = ['pack' => 'Pack', 'carton' => 'Carton'];

    /** The id of the Cigarettes category (name compared without regard to letter case), or null. */
    public static function cigarettesId(): ?int
    {
        $id = Database::value('SELECT id FROM categories WHERE name = :name', ['name' => self::CIGARETTES]);
        return $id === null ? null : (int) $id;
    }

    /** Every category with its number of products (archived products included), by name. */
    public static function all(): array
    {
        return Database::rows(
            'SELECT c.id, c.name, COUNT(p.id) AS product_count
               FROM categories c
               LEFT JOIN products p ON p.category_id = c.id
              GROUP BY c.id, c.name
              ORDER BY c.name'
        );
    }

    /** @return array<int, string> id => name, for drop-down lists */
    public static function options(): array
    {
        $options = [];
        foreach (Database::rows('SELECT id, name FROM categories ORDER BY name') as $row) {
            $options[(int) $row['id']] = $row['name'];
        }
        return $options;
    }

    public static function find(int $id): ?array
    {
        return Database::row(
            'SELECT c.id, c.name, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS product_count
               FROM categories c WHERE c.id = :id',
            ['id' => $id]
        );
    }

    public static function create(string $name): int
    {
        try {
            Database::run('INSERT INTO categories (name) VALUES (:name)', ['name' => $name]);
        } catch (PDOException $e) {
            throw self::friendly($e);
        }
        return (int) Database::pdo()->lastInsertId();
    }

    public static function rename(int $id, string $name): void
    {
        try {
            $statement = Database::run('UPDATE categories SET name = :name WHERE id = :id', ['name' => $name, 'id' => $id]);
        } catch (PDOException $e) {
            throw self::friendly($e);
        }
        if ($statement->rowCount() === 0 && self::find($id) === null) {
            throw new DomainException('That category no longer exists.');
        }
    }

    /**
     * Deletes a category. If it still has products they must be moved to another category
     * ($moveTo), which happens in the same transaction. Returns how many products were moved.
     */
    public static function delete(int $id, ?int $moveTo = null): int
    {
        return Database::transaction(static function () use ($id, $moveTo): int {
            // Locking the category also stops a product from being added to it meanwhile.
            if (Database::row('SELECT id FROM categories WHERE id = :id FOR UPDATE', ['id' => $id]) === null) {
                throw new DomainException('That category no longer exists.');
            }
            $count = (int) Database::value('SELECT COUNT(*) FROM products WHERE category_id = :id', ['id' => $id]);
            if ($count > 0) {
                if ($moveTo === null) {
                    throw new DomainException('This category still has ' . plural($count, 'product')
                        . '. Choose a category to move them to before deleting it.');
                }
                if ($moveTo === $id || Database::row('SELECT id FROM categories WHERE id = :id FOR UPDATE', ['id' => $moveTo]) === null) {
                    throw new DomainException('Choose a different category to move the products to.');
                }
                Database::run(
                    'UPDATE products SET category_id = :to, updated_at = NOW() WHERE category_id = :from',
                    ['to' => $moveTo, 'from' => $id]
                );
            }
            Database::run('DELETE FROM categories WHERE id = :id', ['id' => $id]);
            return $count;
        });
    }

    private static function friendly(PDOException $e): DomainException|PDOException
    {
        return Database::duplicateKey($e) === 'uq_categories_name'
            ? new DomainException('A category with this name already exists.')
            : $e;
    }
}
