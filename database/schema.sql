-- Sari-Sari Store Inventory Management System: database schema
-- Needs MariaDB 10.2 or newer, which enforces CHECK constraints. Built for MariaDB 10.11.
--
-- Money is DECIMAL, never FLOAT. Stock changes only through stock_movements (the inventory
-- ledger), and products.stock_qty / stock_value are running totals of that ledger.
--
-- This file is always the full, current design. A database created from an older version is
-- brought up to date by the files in database/migrations, which tools/install-db.php applies.
-- Install with tools/install-db.php, or import this file into an empty database.

SET NAMES utf8mb4;

-- The one administrator account. CHECK (id = 1) means a second row can never exist.
-- recovery_code_hash is the hash of the recovery code shown once at setup (for a forgotten
-- password); recovery_failed / recovery_locked_until throttle wrong codes. theme is the saved
-- light/dark choice (NULL = follow the device).
CREATE TABLE admin (
    id                     TINYINT UNSIGNED NOT NULL DEFAULT 1,
    username               VARCHAR(50)      NOT NULL,
    password_hash          VARCHAR(255)     NOT NULL,
    failed_logins          TINYINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until           DATETIME         NULL,
    recovery_code_hash     VARCHAR(255)     NULL,
    recovery_created_at    DATETIME         NULL,
    recovery_failed        TINYINT UNSIGNED NOT NULL DEFAULT 0,
    recovery_locked_until  DATETIME         NULL,
    last_login_at          DATETIME         NULL,
    theme                  VARCHAR(5)       NULL,
    created_at             DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at             DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT chk_admin_single_row CHECK (id = 1),
    CONSTRAINT chk_admin_theme CHECK (theme IS NULL OR theme IN ('light', 'dark'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Password reset tokens. Only the SHA-256 hash of a token is stored. A token works while it is
-- unused (used_at), not cancelled by a newer token or a password change (revoked_at) and not
-- past expires_at.
CREATE TABLE password_resets (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    token_hash  CHAR(64)     NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at  DATETIME     NOT NULL,
    used_at     DATETIME     NULL,
    revoked_at  DATETIME     NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_password_resets_token (token_hash),
    CONSTRAINT chk_password_resets_expiry CHECK (expires_at > created_at),
    CONSTRAINT chk_password_resets_closed_once CHECK (used_at IS NULL OR revoked_at IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE categories (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(50)  NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_categories_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- stock_qty and stock_value always equal the latest qty_after / value_after in stock_movements.
-- cost_price is the purchase price per unit. It is set when stock is first entered, when the
-- admin edits it (which revalues the stock on hand) and by restocks (as a weighted average).
-- A product has at most one image: an uploaded file (image_path) or a web link (image_url).
-- updated_at changes only when the admin edits the product, not when its stock moves.
-- brand and variant are for cigarettes (Phase 9): brand required there, variant optional; a
-- cigarette product's unit is its packaging, pack or carton.
CREATE TABLE products (
    id             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    category_id    INT UNSIGNED  NOT NULL,
    name           VARCHAR(120)  NOT NULL,
    brand          VARCHAR(60)   NULL,
    variant        VARCHAR(60)   NULL,
    barcode        VARCHAR(50)   NULL,
    image_path     VARCHAR(255)  NULL,
    image_url      VARCHAR(500)  NULL,
    unit           VARCHAR(20)   NOT NULL DEFAULT 'piece',
    selling_price  DECIMAL(10,2) NOT NULL,
    stock_qty      INT           NOT NULL DEFAULT 0,
    stock_value    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    cost_price     DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
    reorder_level  INT UNSIGNED  NOT NULL DEFAULT 5,
    is_active      TINYINT(1)    NOT NULL DEFAULT 1,
    created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_products_name (name),
    UNIQUE KEY uq_products_barcode (barcode),
    KEY idx_products_category (category_id),
    KEY idx_products_active_stock (is_active, stock_qty),
    CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES categories (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_products_price CHECK (selling_price >= 0),
    CONSTRAINT chk_products_stock CHECK (stock_qty >= 0),
    CONSTRAINT chk_products_value CHECK (stock_value >= 0),
    CONSTRAINT chk_products_empty_has_no_value CHECK (stock_qty > 0 OR stock_value = 0),
    CONSTRAINT chk_products_active CHECK (is_active IN (0, 1)),
    CONSTRAINT chk_products_cost_price CHECK (cost_price >= 0),
    CONSTRAINT chk_products_one_image CHECK (image_path IS NULL OR image_url IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One buying trip or delivery (shown as "Stock in"). total_cost is what was paid: the puhunan
-- spent. purchased_on is the date on the receipt; created_at is when it was recorded.
CREATE TABLE restocks (
    id            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    supplier      VARCHAR(100)  NULL,
    reference_no  VARCHAR(50)   NULL,
    purchased_on  DATE          NOT NULL DEFAULT (CURRENT_DATE),
    total_cost    DECIMAL(12,2) NOT NULL,
    remarks       VARCHAR(255)  NULL,
    status        ENUM('posted', 'voided') NOT NULL DEFAULT 'posted',
    voided_at     DATETIME      NULL,
    void_reason   VARCHAR(255)  NULL,
    form_token    CHAR(32)      NOT NULL,
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_restocks_form_token (form_token),
    KEY idx_restocks_status_date (status, created_at),
    KEY idx_restocks_purchased_on (purchased_on),
    CONSTRAINT chk_restocks_total CHECK (total_cost >= 0),
    CONSTRAINT chk_restocks_void CHECK ((status = 'voided') = (voided_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- quantity is in selling units. line_total is exactly what was paid for the line.
CREATE TABLE restock_items (
    id          INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    restock_id  INT UNSIGNED  NOT NULL,
    product_id  INT UNSIGNED  NOT NULL,
    quantity    INT UNSIGNED  NOT NULL,
    line_total  DECIMAL(12,2) NOT NULL,
    unit_cost   DECIMAL(12,4) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_restock_items_restock (restock_id),
    KEY idx_restock_items_product (product_id),
    CONSTRAINT fk_restock_items_restock FOREIGN KEY (restock_id) REFERENCES restocks (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_restock_items_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_restock_items_quantity CHECK (quantity > 0),
    CONSTRAINT chk_restock_items_total CHECK (line_total >= 0),
    CONSTRAINT chk_restock_items_unit_cost CHECK (unit_cost >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Customers who take goods on utang. name is unique, so the same person is never added twice.
-- What a customer borrowed, paid and still owes is always added up from sales and
-- customer_payments, never stored here. updated_at changes only when the admin edits the customer.
CREATE TABLE customers (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name        VARCHAR(100) NOT NULL,
    phone       VARCHAR(30)  NULL,
    address     VARCHAR(255) NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customers_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A cash sale or an utang (type 'credit'). total_amount is the sum of the lines' line_total and
-- total_cost the sum of their line_cost. A cash sale is paid at the counter
-- (amount_paid = total_amount + change_given). An utang belongs to a customer, is paid later
-- through customer_payments, and keeps balance_before: what the customer owed just before it.
CREATE TABLE sales (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    type            ENUM('cash', 'credit') NOT NULL DEFAULT 'cash',
    customer_id     INT UNSIGNED  NULL,
    total_amount    DECIMAL(12,2) NOT NULL,
    total_cost      DECIMAL(12,2) NOT NULL,
    amount_paid     DECIMAL(12,2) NOT NULL,
    change_given    DECIMAL(12,2) NOT NULL,
    balance_before  DECIMAL(12,2) NULL,
    notes           VARCHAR(255)  NULL,
    status          ENUM('completed', 'voided') NOT NULL DEFAULT 'completed',
    voided_at       DATETIME      NULL,
    void_reason     VARCHAR(255)  NULL,
    form_token      CHAR(32)      NOT NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sales_form_token (form_token),
    KEY idx_sales_status_date (status, created_at),
    KEY idx_sales_date (created_at),
    KEY idx_sales_customer (customer_id, status, created_at),
    KEY idx_sales_type_date (type, status, created_at),
    CONSTRAINT fk_sales_customer FOREIGN KEY (customer_id) REFERENCES customers (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_sales_amounts CHECK (total_amount >= 0 AND total_cost >= 0 AND change_given >= 0),
    CONSTRAINT chk_sales_void CHECK ((status = 'voided') = (voided_at IS NOT NULL)),
    CONSTRAINT chk_sales_payment CHECK (
        (type = 'cash' AND customer_id IS NULL AND balance_before IS NULL AND amount_paid = total_amount + change_given)
        OR (type = 'credit' AND customer_id IS NOT NULL AND balance_before IS NOT NULL AND balance_before >= 0
            AND amount_paid = 0 AND change_given = 0 AND total_amount > 0)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- unit_price, unit_cost and line_cost are frozen at the moment of sale, so later price or cost
-- changes never alter past sales and profit. line_total (the subtotal) = quantity × unit_price.
-- line_cost is the exact cost taken out of stock; unit_cost = line_cost / quantity.
CREATE TABLE sale_items (
    id          INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    sale_id     INT UNSIGNED  NOT NULL,
    product_id  INT UNSIGNED  NOT NULL,
    quantity    INT UNSIGNED  NOT NULL,
    unit_price  DECIMAL(10,2) NOT NULL,
    line_total  DECIMAL(12,2) NOT NULL,
    unit_cost   DECIMAL(12,4) NOT NULL,
    line_cost   DECIMAL(12,2) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sale_items_sale_product (sale_id, product_id),
    KEY idx_sale_items_product (product_id),
    CONSTRAINT fk_sale_items_sale FOREIGN KEY (sale_id) REFERENCES sales (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_sale_items_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_sale_items_quantity CHECK (quantity > 0),
    CONSTRAINT chk_sale_items_price CHECK (unit_price >= 0),
    CONSTRAINT chk_sale_items_total CHECK (line_total = quantity * unit_price),
    CONSTRAINT chk_sale_items_cost CHECK (line_cost >= 0),
    CONSTRAINT chk_sale_items_unit_cost CHECK (unit_cost >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A repack (tingi conversion, Phase 10): source_qty units of one product become target_qty units of
-- another (1 pack -> 20 sticks). value is the stock value that moved, exactly, from one to the other.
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

-- A return of some or all of a sale's items (Phase 10). The sale itself never changes. amount is the
-- returned items' value at the price they were sold for: credit_amount of it comes off the utang it
-- came from (utang only, at most what that utang still owed) and refund_amount is handed back in cash.
-- total_cost is the cost of the returned units (back into stock, or out again as damaged).
-- cost_reversed is how much cost of goods sold the return takes back in the Cash & profit report
-- (cash sale: total_cost; utang: what keeps the cost recovered by payments equal to the cost of what
-- the customer kept). balance_before: the customer's balance just before (utang only), for the receipt.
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

-- The lines of a return. unit_price is the price the item was sold for; line_cost is its share of the
-- sale line's saved cost. item_condition: resalable goes back into stock; damaged comes back and leaves
-- again at once as a damaged stock out, so the loss is shown in the stock losses.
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

-- The inventory ledger: one row for every change in stock or stock value, never edited.
-- Opening stock, stock out, count adjustments and purchase price changes are recorded only here.
-- sale_return rows link to the returned line (a damaged return also has a stock_out linked to it);
-- repack_out / repack_in rows link to their conversion.
-- A cost_change row revalues the stock on hand: no quantity change, only a value change.
-- chk_movements_qty fixes which way each type may move the stock (a sale can only reduce it...).
CREATE TABLE stock_movements (
    id               INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    product_id       INT UNSIGNED  NOT NULL,
    type             ENUM('opening', 'restock', 'restock_void', 'sale', 'sale_void', 'stock_out', 'adjustment', 'cost_change',
                          'sale_return', 'repack_out', 'repack_in') NOT NULL,
    qty_change       INT           NOT NULL,
    value_change     DECIMAL(12,2) NOT NULL,
    qty_after        INT           NOT NULL,
    value_after      DECIMAL(12,2) NOT NULL,
    reason           ENUM('damaged', 'expired', 'lost', 'personal_use', 'count_correction', 'other') NULL,
    remarks          VARCHAR(255)  NULL,
    restock_item_id  INT UNSIGNED  NULL,
    sale_item_id     INT UNSIGNED  NULL,
    sale_return_item_id INT UNSIGNED NULL,
    conversion_id    INT UNSIGNED  NULL,
    created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_movements_product (product_id, id),
    KEY idx_movements_type_date (type, created_at),
    KEY idx_movements_date (created_at),
    KEY idx_movements_restock_item (restock_item_id),
    KEY idx_movements_sale_item (sale_item_id),
    KEY idx_movements_sale_return_item (sale_return_item_id),
    KEY idx_movements_conversion (conversion_id),
    CONSTRAINT fk_movements_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_movements_restock_item FOREIGN KEY (restock_item_id) REFERENCES restock_items (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_movements_sale_item FOREIGN KEY (sale_item_id) REFERENCES sale_items (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_movements_sale_return_item FOREIGN KEY (sale_return_item_id) REFERENCES sale_return_items (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_movements_conversion FOREIGN KEY (conversion_id) REFERENCES conversions (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_movements_balances CHECK (qty_after >= 0 AND value_after >= 0 AND (qty_after > 0 OR value_after = 0)),
    CONSTRAINT chk_movements_links CHECK (
        (type IN ('restock', 'restock_void')) = (restock_item_id IS NOT NULL)
        AND (type IN ('sale', 'sale_void')) = (sale_item_id IS NOT NULL)
        AND (type IN ('repack_out', 'repack_in')) = (conversion_id IS NOT NULL)
        AND (type <> 'sale_return' OR sale_return_item_id IS NOT NULL)
        AND (sale_return_item_id IS NULL OR type IN ('sale_return', 'stock_out'))
    ),
    CONSTRAINT chk_movements_same_direction CHECK (type = 'cost_change' OR value_change = 0 OR (value_change > 0) = (qty_change > 0)),
    CONSTRAINT chk_movements_reason CHECK ((type IN ('stock_out', 'adjustment')) = (reason IS NOT NULL)),
    CONSTRAINT chk_movements_qty CHECK (CASE type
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
    END)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Money received from a customer for their utang. amount can never be more than what the customer
-- owed (balance_before). A voided payment stays on record but no longer counts.
CREATE TABLE customer_payments (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    customer_id     INT UNSIGNED  NOT NULL,
    amount          DECIMAL(12,2) NOT NULL,
    balance_before  DECIMAL(12,2) NOT NULL,
    notes           VARCHAR(255)  NULL,
    status          ENUM('recorded', 'voided') NOT NULL DEFAULT 'recorded',
    voided_at       DATETIME      NULL,
    void_reason     VARCHAR(255)  NULL,
    form_token      CHAR(32)      NOT NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_customer_payments_form_token (form_token),
    KEY idx_customer_payments_customer (customer_id, status, created_at),
    KEY idx_customer_payments_status_date (status, created_at),
    CONSTRAINT fk_customer_payments_customer FOREIGN KEY (customer_id) REFERENCES customers (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_customer_payments_amount CHECK (amount > 0 AND balance_before >= amount),
    CONSTRAINT chk_customer_payments_void CHECK ((status = 'voided') = (voided_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- How a payment is split across the customer's utang. cost_portion is the purchase cost this part
-- of the payment recovers (amount x the utang's total_cost / total_amount; the part that clears an
-- utang takes the exact rest), so cost of goods sold follows the money received. balance_after is
-- what that utang still owed right after, for the receipt.
CREATE TABLE payment_allocations (
    id             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    payment_id     INT UNSIGNED  NOT NULL,
    sale_id        INT UNSIGNED  NOT NULL,
    amount         DECIMAL(12,2) NOT NULL,
    cost_portion   DECIMAL(12,2) NOT NULL,
    balance_after  DECIMAL(12,2) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payment_allocations_payment_sale (payment_id, sale_id),
    KEY idx_payment_allocations_sale (sale_id),
    CONSTRAINT fk_payment_allocations_payment FOREIGN KEY (payment_id) REFERENCES customer_payments (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_payment_allocations_sale FOREIGN KEY (sale_id) REFERENCES sales (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_payment_allocations_amounts CHECK (amount > 0 AND cost_portion >= 0 AND balance_after >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Operating expenses (rent, electricity, wages...), for net profit. A voided expense stays on record.
CREATE TABLE expenses (
    id           INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    spent_on     DATE          NOT NULL,
    category     VARCHAR(50)   NOT NULL,
    description  VARCHAR(255)  NULL,
    amount       DECIMAL(12,2) NOT NULL,
    status       ENUM('recorded', 'voided') NOT NULL DEFAULT 'recorded',
    voided_at    DATETIME      NULL,
    void_reason  VARCHAR(255)  NULL,
    form_token   CHAR(32)      NOT NULL,
    created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_expenses_form_token (form_token),
    KEY idx_expenses_status_date (status, spent_on),
    CONSTRAINT chk_expenses_amount CHECK (amount > 0),
    CONSTRAINT chk_expenses_void CHECK ((status = 'voided') = (voided_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cloud hosting: logins, product photos and small settings kept in the database, because a cloud
-- web server keeps no files between restarts (see migration 0008 and docs/CLOUD_DEPLOYMENT.md).
-- On the store computer these stay empty.
CREATE TABLE sessions (
    id          VARCHAR(128)  NOT NULL,
    data        MEDIUMBLOB    NOT NULL,
    expires_at  INT UNSIGNED  NOT NULL,
    PRIMARY KEY (id),
    KEY idx_sessions_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_images (
    name          VARCHAR(40)   NOT NULL,
    content_type  VARCHAR(20)   NOT NULL,
    data          MEDIUMBLOB    NOT NULL,
    size          INT UNSIGNED  NOT NULL,
    sha256        CHAR(64)      NOT NULL,
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (name),
    CONSTRAINT chk_product_images_name CHECK (name REGEXP '^[0-9a-f]{32}\\.(jpg|png|gif|webp)$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE app_settings (
    name        VARCHAR(50)  NOT NULL,
    value       TEXT         NOT NULL,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
