-- Browsers where a person chose "remember this device" after the second
-- sign-in step. The browser holds a random token in a cookie; only its keyed
-- hash is stored here.

CREATE TABLE mfa_remembered_devices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    user_agent VARCHAR(255) NULL,
    ip VARCHAR(45) NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    last_used_at DATETIME NULL,
    UNIQUE KEY uq_mfa_remembered_devices_token (token_hash),
    KEY ix_mfa_remembered_devices_user (user_id),
    CONSTRAINT fk_mfa_remembered_devices_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
