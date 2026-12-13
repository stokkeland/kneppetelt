-- 0004: storages, spaces, groups, items, uploads.
-- See docs/plan/03-data-model.md ("Corp access") and 05-sharing-and-receiving.md.
-- Never edit this file once released: add a new migration instead.

-- A configured storage backend: a local folder or an Azure Blob container.
CREATE TABLE storages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    name VARCHAR(100) NOT NULL,
    driver ENUM('local', 'azure_blob') NOT NULL,
    -- JSON settings (root path, or account/container/key), encrypted with the app key.
    settings_enc TEXT NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_storages_uuid (uuid),
    UNIQUE KEY uq_storages_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A folder root inside a storage. Two spaces on the same storage never
-- overlap (checked by the application when a space is created).
CREATE TABLE spaces (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    slug VARCHAR(64) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(500) NULL,
    storage_id BIGINT UNSIGNED NOT NULL,
    root_path VARCHAR(255) NOT NULL,
    kind ENUM('share', 'inbox') NOT NULL DEFAULT 'share',
    classification ENUM('standard', 'sensitive') NOT NULL DEFAULT 'standard',
    -- NULL = unlimited (admin only). Default comes from spaces.default_quota_bytes.
    quota_bytes BIGINT UNSIGNED NULL,
    -- Highest quota warning already sent (80, 95), reset when usage drops.
    quota_warned_percent TINYINT UNSIGNED NULL,
    default_link_ttl_days INT UNSIGNED NULL,
    max_link_ttl_days INT UNSIGNED NULL,
    archived_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_spaces_uuid (uuid),
    UNIQUE KEY uq_spaces_slug (slug),
    UNIQUE KEY uq_spaces_root (storage_id, root_path),
    CONSTRAINT fk_spaces_storage FOREIGN KEY (storage_id) REFERENCES storages (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Groups of corp users. (Named user_groups: GROUPS is a reserved word in SQL.)
CREATE TABLE user_groups (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    name VARCHAR(100) NOT NULL,
    description VARCHAR(500) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_user_groups_uuid (uuid),
    UNIQUE KEY uq_user_groups_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Membership carries the role (decision 5, option A).
CREATE TABLE group_members (
    group_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    role ENUM('manager', 'contributor', 'viewer', 'owned_only') NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (group_id, user_id),
    KEY ix_group_members_user (user_id),
    CONSTRAINT fk_group_members_group FOREIGN KEY (group_id) REFERENCES user_groups (id) ON DELETE CASCADE,
    CONSTRAINT fk_group_members_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which groups can use which spaces.
CREATE TABLE space_grants (
    space_id BIGINT UNSIGNED NOT NULL,
    group_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (space_id, group_id),
    KEY ix_space_grants_group (group_id),
    CONSTRAINT fk_space_grants_space FOREIGN KEY (space_id) REFERENCES spaces (id) ON DELETE CASCADE,
    CONSTRAINT fk_space_grants_group FOREIGN KEY (group_id) REFERENCES user_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Files and folders. The database is the authoritative index; the storage
-- holds the bytes at readable paths that mirror this tree.
CREATE TABLE items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    space_id BIGINT UNSIGNED NOT NULL,
    parent_id BIGINT UNSIGNED NULL,
    name VARCHAR(255) NOT NULL,
    is_folder TINYINT(1) NOT NULL DEFAULT 0,
    -- Path of the file in the storage (never shown to guests).
    storage_key VARCHAR(1024) NOT NULL,
    size BIGINT UNSIGNED NOT NULL DEFAULT 0,
    mime_type VARCHAR(150) NULL,
    sha256 CHAR(64) NULL,
    uploaded_by_user_id BIGINT UNSIGNED NULL,
    -- NULL = same as the space; 'sensitive' raises one item in a standard space.
    classification ENUM('sensitive') NULL,
    -- Files only. pending: not scanned yet (cannot be downloaded or shared).
    scan_status ENUM('pending', 'clean', 'infected', 'skipped') NULL,
    scan_detail VARCHAR(255) NULL,
    scanned_at DATETIME NULL,
    deleted_at DATETIME NULL,
    deleted_by_user_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    -- Helpers for "unique name among live siblings" (NULL never collides).
    parent_key BIGINT UNSIGNED AS (COALESCE(parent_id, 0)) STORED,
    live_marker TINYINT AS (IF(deleted_at IS NULL, 1, NULL)) STORED,
    UNIQUE KEY uq_items_uuid (uuid),
    UNIQUE KEY uq_items_sibling_name (space_id, parent_key, name, live_marker),
    KEY ix_items_parent (space_id, parent_id),
    KEY ix_items_scan (scan_status),
    KEY ix_items_deleted (deleted_at),
    KEY ix_items_uploader (uploaded_by_user_id),
    CONSTRAINT fk_items_space FOREIGN KEY (space_id) REFERENCES spaces (id),
    CONSTRAINT fk_items_parent FOREIGN KEY (parent_id) REFERENCES items (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Chunked, resumable uploads in progress. Chunks are appended to a temporary
-- file in var/tmp/uploads/; the finished file is scanned, then stored.
CREATE TABLE upload_sessions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    space_id BIGINT UNSIGNED NOT NULL,
    parent_id BIGINT UNSIGNED NULL,
    name VARCHAR(255) NOT NULL,
    total_bytes BIGINT UNSIGNED NOT NULL,
    received_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    chunk_bytes INT UNSIGNED NOT NULL,
    status ENUM('receiving', 'complete', 'abandoned') NOT NULL DEFAULT 'receiving',
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_upload_sessions_uuid (uuid),
    KEY ix_upload_sessions_expires (status, expires_at),
    CONSTRAINT fk_upload_sessions_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_upload_sessions_space FOREIGN KEY (space_id) REFERENCES spaces (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
