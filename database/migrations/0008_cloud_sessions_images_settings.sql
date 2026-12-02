-- Cloud hosting (docs/CLOUD_DEPLOYMENT.md): a cloud web server keeps no files between restarts, so
-- what the store computer keeps in folders is kept in the database there instead.
--
-- sessions        logins (on the store computer: storage/sessions)
-- product_images  uploaded product photos (on the store computer: uploads/products). name is the
--                 same random file name the photo has in uploads/products, so products.image_path
--                 ('uploads/products/<name>') means the same photo in both places.
-- app_settings    small values the system must remember, such as the outcome of the last backup
--                 (on the store computer: storage/backups/backup-status.json)
--
-- On the store computer (XAMPP) these tables stay empty and nothing else changes.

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
