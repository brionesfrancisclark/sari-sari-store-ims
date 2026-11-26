-- Phase 9: the Cigarettes category. Cigarette products are ordinary products (same table, same
-- stock, sales and utang); they also have a brand (required for cigarettes) and an optional
-- variant. Their packaging, pack or carton, is the product's selling unit. No new table.

ALTER TABLE products
    ADD COLUMN brand VARCHAR(60) NULL AFTER name,
    ADD COLUMN variant VARCHAR(60) NULL AFTER brand;

-- Kept if the store already made a category with this name.
INSERT IGNORE INTO categories (name) VALUES ('Cigarettes');
