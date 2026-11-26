-- Phase 8: customers and utang (sales of type credit), payments split across utang, and
-- operating expenses. Existing sales become type 'cash'; nothing else changes.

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

ALTER TABLE sales
    ADD COLUMN type ENUM('cash', 'credit') NOT NULL DEFAULT 'cash' AFTER id,
    ADD COLUMN customer_id INT UNSIGNED NULL AFTER type,
    ADD COLUMN balance_before DECIMAL(12,2) NULL AFTER change_given,
    ADD KEY idx_sales_customer (customer_id, status, created_at),
    ADD KEY idx_sales_type_date (type, status, created_at),
    ADD CONSTRAINT fk_sales_customer FOREIGN KEY (customer_id) REFERENCES customers (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE sales DROP CONSTRAINT chk_sales_cash;

ALTER TABLE sales ADD CONSTRAINT chk_sales_payment CHECK (
    (type = 'cash' AND customer_id IS NULL AND balance_before IS NULL AND amount_paid = total_amount + change_given)
    OR (type = 'credit' AND customer_id IS NOT NULL AND balance_before IS NOT NULL AND balance_before >= 0
        AND amount_paid = 0 AND change_given = 0 AND total_amount > 0)
);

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
