-- Phase 10: partial returns and refunds, and repack (tingi) conversions.
--
-- A return takes back some or all of a sale's or utang's items. The sale itself is never changed:
-- the return is its own record (sale_returns + sale_return_items), so the original sale, its
-- receipt and its payments stay exactly as they were. Resalable items go back into stock at the
-- cost they left with; damaged ones come back and leave again at once as a "damaged" stock out.
--
-- A repack (conversions) turns units of one product into units of another (1 pack -> 20 sticks,
-- 1 sack -> 50 kilos). The stock value of the units taken out moves, exactly, to the new units.

CREATE TABLE conversions (
    id                 INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    source_product_id  INT UNSIGNED  NOT NULL,
    source_qty         INT UNSIGNED  NOT NULL,
    target_product_id  INT UNSIGNED  NOT NULL,
    target_qty         INT UNSIGNED  NOT NULL,
    value              DECIMAL(12,2) NOT NULL,
    remarks            VARCHAR(255)  NULL,
    status             ENUM('posted', 'voided') NOT NULL DEFAULT 'posted',
    voided_at          DATETIME      NULL,
    void_reason        VARCHAR(255)  NULL,
    form_token         CHAR(32)      NOT NULL,
    created_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_conversions_form_token (form_token),
    KEY idx_conversions_source (source_product_id, id),
    KEY idx_conversions_target (target_product_id),
    KEY idx_conversions_date (created_at),
    CONSTRAINT fk_conversions_source FOREIGN KEY (source_product_id) REFERENCES products (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_conversions_target FOREIGN KEY (target_product_id) REFERENCES products (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_conversions_products CHECK (source_product_id <> target_product_id),
    CONSTRAINT chk_conversions_qty CHECK (source_qty > 0 AND target_qty > 0),
    CONSTRAINT chk_conversions_value CHECK (value >= 0),
    CONSTRAINT chk_conversions_void CHECK ((status = 'voided') = (voided_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sale_returns (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    sale_id         INT UNSIGNED  NOT NULL,
    amount          DECIMAL(12,2) NOT NULL,
    credit_amount   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    refund_amount   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    total_cost      DECIMAL(12,2) NOT NULL,
    cost_reversed   DECIMAL(12,2) NOT NULL,
    balance_before  DECIMAL(12,2) NULL,
    reason          ENUM('defective', 'expired', 'wrong_item', 'changed_mind', 'other') NOT NULL,
    notes           VARCHAR(255)  NULL,
    form_token      CHAR(32)      NOT NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sale_returns_form_token (form_token),
    KEY idx_sale_returns_sale (sale_id, id),
    KEY idx_sale_returns_date (created_at),
    CONSTRAINT fk_sale_returns_sale FOREIGN KEY (sale_id) REFERENCES sales (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_sale_returns_amounts CHECK (amount > 0 AND credit_amount >= 0 AND refund_amount >= 0
        AND credit_amount + refund_amount = amount AND total_cost >= 0),
    CONSTRAINT chk_sale_returns_balance CHECK (balance_before IS NULL OR balance_before >= 0),
    CONSTRAINT chk_sale_returns_other CHECK (reason <> 'other' OR notes IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sale_return_items (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    return_id       INT UNSIGNED  NOT NULL,
    sale_item_id    INT UNSIGNED  NOT NULL,
    product_id      INT UNSIGNED  NOT NULL,
    quantity        INT UNSIGNED  NOT NULL,
    unit_price      DECIMAL(10,2) NOT NULL,
    line_total      DECIMAL(12,2) NOT NULL,
    line_cost       DECIMAL(12,2) NOT NULL,
    item_condition  ENUM('resalable', 'damaged') NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sale_return_items_line (return_id, sale_item_id, item_condition),
    KEY idx_sale_return_items_sale_item (sale_item_id),
    KEY idx_sale_return_items_product (product_id),
    CONSTRAINT fk_sale_return_items_return FOREIGN KEY (return_id) REFERENCES sale_returns (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_sale_return_items_sale_item FOREIGN KEY (sale_item_id) REFERENCES sale_items (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_sale_return_items_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_sale_return_items_quantity CHECK (quantity > 0),
    CONSTRAINT chk_sale_return_items_total CHECK (line_total = quantity * unit_price),
    CONSTRAINT chk_sale_return_items_cost CHECK (line_cost >= 0 AND unit_price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The ledger learns three movement types: sale_return (+), repack_out (-) and repack_in (+).
ALTER TABLE stock_movements
    DROP CONSTRAINT chk_movements_links,
    DROP CONSTRAINT chk_movements_qty;

ALTER TABLE stock_movements
    MODIFY type ENUM('opening', 'restock', 'restock_void', 'sale', 'sale_void', 'stock_out', 'adjustment', 'cost_change',
                     'sale_return', 'repack_out', 'repack_in') NOT NULL,
    ADD COLUMN sale_return_item_id INT UNSIGNED NULL AFTER sale_item_id,
    ADD COLUMN conversion_id INT UNSIGNED NULL AFTER sale_return_item_id,
    ADD KEY idx_movements_sale_return_item (sale_return_item_id),
    ADD KEY idx_movements_conversion (conversion_id),
    ADD CONSTRAINT fk_movements_sale_return_item FOREIGN KEY (sale_return_item_id) REFERENCES sale_return_items (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT fk_movements_conversion FOREIGN KEY (conversion_id) REFERENCES conversions (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE stock_movements
    ADD CONSTRAINT chk_movements_links CHECK (
        (type IN ('restock', 'restock_void')) = (restock_item_id IS NOT NULL)
        AND (type IN ('sale', 'sale_void')) = (sale_item_id IS NOT NULL)
        AND (type IN ('repack_out', 'repack_in')) = (conversion_id IS NOT NULL)
        AND (type <> 'sale_return' OR sale_return_item_id IS NOT NULL)
        AND (sale_return_item_id IS NULL OR type IN ('sale_return', 'stock_out'))
    ),
    ADD CONSTRAINT chk_movements_qty CHECK (CASE type
        WHEN 'opening' THEN qty_change > 0
        WHEN 'restock' THEN qty_change > 0
        WHEN 'sale_void' THEN qty_change > 0
        WHEN 'sale_return' THEN qty_change > 0
        WHEN 'repack_in' THEN qty_change > 0
        WHEN 'restock_void' THEN qty_change < 0
        WHEN 'sale' THEN qty_change < 0
        WHEN 'stock_out' THEN qty_change < 0
        WHEN 'repack_out' THEN qty_change < 0
        WHEN 'adjustment' THEN qty_change <> 0
        ELSE qty_change = 0 AND value_change <> 0
    END);
