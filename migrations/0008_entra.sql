-- Phase 5: external sign-in providers (Entra ID), linked identities and
-- just-in-time provisioning rules. See docs/plan/03-data-model.md.

CREATE TABLE auth_providers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    type VARCHAR(20) NOT NULL,
    name VARCHAR(100) NOT NULL,
    settings_enc TEXT NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_auth_providers_uuid (uuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_identities (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    provider_id BIGINT UNSIGNED NOT NULL,
    subject VARCHAR(200) NOT NULL,
    upn VARCHAR(254) NULL,
    external_email VARCHAR(254) NULL,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_user_identities_subject (provider_id, subject),
    KEY ix_user_identities_user (user_id),
    CONSTRAINT fk_user_identities_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_user_identities_provider FOREIGN KEY (provider_id) REFERENCES auth_providers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE provisioning_rules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    provider_id BIGINT UNSIGNED NOT NULL,
    priority INT NOT NULL DEFAULT 100,
    match_domains TEXT NOT NULL,
    match_group_id VARCHAR(64) NULL,
    default_groups TEXT NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_provisioning_rules_uuid (uuid),
    KEY ix_provisioning_rules_provider (provider_id, priority),
    CONSTRAINT fk_provisioning_rules_provider FOREIGN KEY (provider_id) REFERENCES auth_providers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
