-- Phase 5: optional notes on a sale, and the purchase cost per unit saved on each sale line
-- (the cost at the moment of sale, kept even if the product's purchase price changes later).

ALTER TABLE sales
    ADD COLUMN notes VARCHAR(255) NULL AFTER change_given;

ALTER TABLE sale_items
    ADD COLUMN unit_cost DECIMAL(12,4) NOT NULL DEFAULT 0.0000 AFTER line_total;

UPDATE sale_items SET unit_cost = ROUND(line_cost / quantity, 4);

ALTER TABLE sale_items
    ALTER COLUMN unit_cost DROP DEFAULT,
    ADD CONSTRAINT chk_sale_items_unit_cost CHECK (unit_cost >= 0);
