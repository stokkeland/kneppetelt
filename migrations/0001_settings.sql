-- 0001: runtime settings and module switches.
-- See docs/plan/02-architecture.md ("Configuration layers", "Module system").
-- Never edit this file once released: add a new migration instead.

-- Admin-changeable settings. Values are JSON. A setting not stored here falls
-- back to config/local.php, then config/defaults.php.
CREATE TABLE settings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(191) NOT NULL,
    value LONGTEXT NOT NULL CHECK (JSON_VALID(value)),
    -- References users.id once that table exists (phase 1).
    updated_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_settings_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which modules are switched on, and their settings. Secrets inside
-- `settings` are encrypted by the application before they are stored.
CREATE TABLE module_settings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    module_id VARCHAR(100) NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    settings LONGTEXT NOT NULL DEFAULT '{}' CHECK (JSON_VALID(settings)),
    updated_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_module_settings_module (module_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
