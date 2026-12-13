-- 0002: users, sessions, MFA, password tokens, rate limits.
-- See docs/plan/03-data-model.md ("Identity") and 04-auth-and-access.md.
-- Never edit this file once released: add a new migration instead.

CREATE TABLE users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    -- Username for everyone. Stored lower-case.
    email VARCHAR(254) NOT NULL,
    -- Required for admin and staff users.
    display_name VARCHAR(200) NULL,
    user_type ENUM('admin', 'staff', 'guest') NOT NULL,
    status ENUM('invited', 'active', 'disabled') NOT NULL DEFAULT 'invited',
    -- Argon2id. NULL until the user sets a password, or for SSO-only users.
    password_hash VARCHAR(255) NULL,
    password_changed_at DATETIME NULL,
    -- NULL = follow the MFA policy; 0/1 = per-user override set by an admin.
    mfa_required TINYINT(1) NULL,
    -- Guests only (phase 3): the group whose managers manage this guest.
    sponsor_group_id BIGINT UNSIGNED NULL,
    -- May still use local login when SSO is enforced (phase 5). CLI only.
    break_glass TINYINT(1) NOT NULL DEFAULT 0,
    theme VARCHAR(50) NULL,
    locale VARCHAR(10) NULL,
    last_login_at DATETIME NULL,
    failed_login_count INT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_users_uuid (uuid),
    UNIQUE KEY uq_users_email (email),
    KEY ix_users_type_status (user_type, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Authenticator-app (TOTP) factors. Email codes need no enrollment.
CREATE TABLE mfa_totp (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    -- Base32 secret, encrypted with the app key.
    secret_enc TEXT NOT NULL,
    -- NULL until the user has entered a first valid code.
    confirmed_at DATETIME NULL,
    -- Last accepted 30-second step: a code can never be used twice.
    last_used_step BIGINT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_mfa_totp_user (user_id),
    CONSTRAINT fk_mfa_totp_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-time recovery codes, stored as keyed hashes.
CREATE TABLE mfa_recovery_codes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    code_hash CHAR(64) NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    KEY ix_mfa_recovery_user (user_id),
    CONSTRAINT fk_mfa_recovery_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Emailed one-time codes (login second factor).
CREATE TABLE mfa_email_codes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    code_hash CHAR(64) NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    expires_at DATETIME NOT NULL,
    consumed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    KEY ix_mfa_email_user (user_id, created_at),
    KEY ix_mfa_email_expires (expires_at),
    CONSTRAINT fk_mfa_email_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Invitation and password-reset links. Only a keyed hash of the token is stored.
CREATE TABLE password_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    purpose ENUM('invite', 'reset') NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_password_tokens_hash (token_hash),
    KEY ix_password_tokens_user (user_id),
    CONSTRAINT fk_password_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Server-side sessions. `id` is a keyed hash of the cookie value, so a
-- database leak does not reveal usable session cookies.
CREATE TABLE sessions (
    id CHAR(64) NOT NULL PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,
    mfa_passed TINYINT(1) NOT NULL DEFAULT 0,
    data LONGTEXT NOT NULL DEFAULT '{}' CHECK (JSON_VALID(data)),
    ip VARCHAR(45) NULL,
    user_agent VARCHAR(255) NULL,
    created_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    KEY ix_sessions_user (user_id),
    KEY ix_sessions_expires (expires_at),
    CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fixed-window counters for rate limiting (login attempts, code requests).
-- `bucket` is a keyed hash, so IPs and emails are not stored in clear.
CREATE TABLE rate_limits (
    bucket CHAR(64) NOT NULL PRIMARY KEY,
    hits INT UNSIGNED NOT NULL,
    window_ends_at DATETIME NOT NULL,
    KEY ix_rate_limits_window (window_ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
