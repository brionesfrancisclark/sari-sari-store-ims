-- Phase 4: a purchase date on each stock-in, "stock out" as its own movement type, and a rule
-- for each movement type on which way it may change the stock.

ALTER TABLE restocks
    ADD COLUMN purchased_on DATE NOT NULL DEFAULT (CURRENT_DATE) AFTER reference_no,
    ADD KEY idx_restocks_purchased_on (purchased_on);

ALTER TABLE stock_movements
    DROP CONSTRAINT chk_movements_reason,
    DROP CONSTRAINT chk_movements_qty;

ALTER TABLE stock_movements
    MODIFY type ENUM('opening', 'restock', 'restock_void', 'sale', 'sale_void', 'stock_out', 'adjustment', 'cost_change') NOT NULL;

ALTER TABLE stock_movements
    ADD CONSTRAINT chk_movements_reason CHECK ((type IN ('stock_out', 'adjustment')) = (reason IS NOT NULL)),
    ADD CONSTRAINT chk_movements_qty CHECK (CASE type
        WHEN 'opening' THEN qty_change > 0
        WHEN 'restock' THEN qty_change > 0
        WHEN 'sale_void' THEN qty_change > 0
        WHEN 'restock_void' THEN qty_change < 0
        WHEN 'sale' THEN qty_change < 0
        WHEN 'stock_out' THEN qty_change < 0
        WHEN 'adjustment' THEN qty_change <> 0
        ELSE qty_change = 0 AND value_change <> 0
    END);
