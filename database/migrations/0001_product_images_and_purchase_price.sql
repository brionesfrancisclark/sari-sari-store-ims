-- Phase 3: product images, an editable purchase price, and a "last updated" date that
-- changes only when the product's details are edited (not every time stock moves).

ALTER TABLE products DROP CONSTRAINT chk_products_last_cost;

ALTER TABLE products
    CHANGE last_cost cost_price DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
    MODIFY unit VARCHAR(20) NOT NULL DEFAULT 'piece',
    MODIFY updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ADD COLUMN image_path VARCHAR(255) NULL AFTER barcode,
    ADD COLUMN image_url VARCHAR(500) NULL AFTER image_path;

ALTER TABLE products
    ADD CONSTRAINT chk_products_cost_price CHECK (cost_price >= 0),
    ADD CONSTRAINT chk_products_one_image CHECK (image_path IS NULL OR image_url IS NULL);

-- Changing the purchase price revalues the stock on hand: a ledger row with no quantity change.
ALTER TABLE stock_movements
    DROP CONSTRAINT chk_movements_qty,
    DROP CONSTRAINT chk_movements_same_direction;

ALTER TABLE stock_movements
    MODIFY type ENUM('opening', 'restock', 'restock_void', 'sale', 'sale_void', 'adjustment', 'cost_change') NOT NULL;

ALTER TABLE stock_movements
    ADD CONSTRAINT chk_movements_qty CHECK (IF(type = 'cost_change', qty_change = 0 AND value_change <> 0, qty_change <> 0)),
    ADD CONSTRAINT chk_movements_same_direction CHECK (type = 'cost_change' OR value_change = 0 OR (value_change > 0) = (qty_change > 0));
