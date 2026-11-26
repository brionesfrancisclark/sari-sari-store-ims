-- Phase 7: the admin's light/dark theme, the recovery code for a forgotten password, and
-- password reset tokens. Codes and tokens are stored only as hashes.

ALTER TABLE admin
    ADD COLUMN recovery_code_hash VARCHAR(255) NULL AFTER locked_until,
    ADD COLUMN recovery_created_at DATETIME NULL AFTER recovery_code_hash,
    ADD COLUMN recovery_failed TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER recovery_created_at,
    ADD COLUMN recovery_locked_until DATETIME NULL AFTER recovery_failed,
    ADD COLUMN theme VARCHAR(5) NULL AFTER last_login_at,
    ADD CONSTRAINT chk_admin_theme CHECK (theme IS NULL OR theme IN ('light', 'dark'));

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
