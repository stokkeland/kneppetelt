-- 0006: outgoing sharing: links, recipients, guest lists, recipient lists, access log.
-- See docs/plan/03-data-model.md ("Outgoing sharing") and 05-sharing-and-receiving.md.
-- Never edit this file once released: add a new migration instead.

-- Named sets of guest users (e.g. everyone at one client), owned by a group.
CREATE TABLE guest_lists (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    group_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_guest_lists_uuid (uuid),
    UNIQUE KEY uq_guest_lists_name (group_id, name),
    CONSTRAINT fk_guest_lists_group FOREIGN KEY (group_id) REFERENCES user_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE guest_list_members (
    list_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (list_id, user_id),
    CONSTRAINT fk_guest_list_members_list FOREIGN KEY (list_id) REFERENCES guest_lists (id) ON DELETE CASCADE,
    CONSTRAINT fk_guest_list_members_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Named sets of email addresses without accounts, for mass distribution.
CREATE TABLE recipient_lists (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    name VARCHAR(100) NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_recipient_lists_uuid (uuid),
    UNIQUE KEY uq_recipient_lists_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE recipient_list_entries (
    list_id BIGINT UNSIGNED NOT NULL,
    email VARCHAR(254) NOT NULL,
    name VARCHAR(200) NULL,
    PRIMARY KEY (list_id, email),
    CONSTRAINT fk_recipient_list_entries_list FOREIGN KEY (list_id) REFERENCES recipient_lists (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An outgoing grant: files offered to recipients for a limited time.
CREATE TABLE share_links (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    space_id BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    -- guest: recipients sign in; token: a personal link each; public: one link for anyone.
    mode ENUM('guest', 'token', 'public') NOT NULL,
    classification ENUM('standard', 'sensitive') NOT NULL,
    title VARCHAR(200) NOT NULL,
    message TEXT NULL,
    expires_at DATETIME NOT NULL,
    max_downloads_total INT UNSIGNED NULL,
    max_downloads_per_window INT UNSIGNED NULL,
    window_seconds INT UNSIGNED NULL,
    max_downloads_per_recipient INT UNSIGNED NULL,
    -- token mode: recipients confirm a code sent to their address first.
    verify_email TINYINT(1) NOT NULL DEFAULT 0,
    -- public mode only.
    public_token_hash CHAR(64) NULL,
    public_token_enc TEXT NULL,
    passphrase_hash VARCHAR(255) NULL,
    notify_on_download TINYINT(1) NOT NULL DEFAULT 0,
    ended_at DATETIME NULL,
    ended_reason ENUM('expired', 'revoked', 'items_removed', 'limit_reached') NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_share_links_uuid (uuid),
    UNIQUE KEY uq_share_links_public_token (public_token_hash),
    KEY ix_share_links_creator (created_by),
    KEY ix_share_links_space (space_id),
    KEY ix_share_links_live (ended_at, expires_at),
    CONSTRAINT fk_share_links_space FOREIGN KEY (space_id) REFERENCES spaces (id),
    CONSTRAINT fk_share_links_creator FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE share_link_items (
    link_id BIGINT UNSIGNED NOT NULL,
    item_id BIGINT UNSIGNED NOT NULL,
    -- Set when the file was deleted, or became sensitive under a token/public link.
    removed_at DATETIME NULL,
    PRIMARY KEY (link_id, item_id),
    KEY ix_share_link_items_item (item_id),
    CONSTRAINT fk_share_link_items_link FOREIGN KEY (link_id) REFERENCES share_links (id) ON DELETE CASCADE,
    CONSTRAINT fk_share_link_items_item FOREIGN KEY (item_id) REFERENCES items (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per person a guest or token link goes to, each with their own link.
CREATE TABLE share_recipients (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    link_id BIGINT UNSIGNED NOT NULL,
    -- guest mode: the account that must be signed in. token mode: NULL.
    user_id BIGINT UNSIGNED NULL,
    email VARCHAR(254) NOT NULL,
    name VARCHAR(200) NULL,
    token_hash CHAR(64) NOT NULL,
    -- Encrypted copy so the sender can copy the link again; erased when the link ends.
    token_enc TEXT NULL,
    download_count INT UNSIGNED NOT NULL DEFAULT 0,
    last_access_at DATETIME NULL,
    revoked_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_share_recipients_uuid (uuid),
    UNIQUE KEY uq_share_recipients_token (token_hash),
    KEY ix_share_recipients_link (link_id),
    KEY ix_share_recipients_user (user_id),
    CONSTRAINT fk_share_recipients_link FOREIGN KEY (link_id) REFERENCES share_links (id) ON DELETE CASCADE,
    CONSTRAINT fk_share_recipients_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every view and download through a link. Download limits are counted here:
-- "started" rows hold a slot while a download runs, so parallel downloads
-- cannot exceed a limit; aborted ones do not count.
CREATE TABLE access_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    link_id BIGINT UNSIGNED NOT NULL,
    recipient_id BIGINT UNSIGNED NULL,
    item_id BIGINT UNSIGNED NULL,
    kind ENUM('view', 'download') NOT NULL,
    status ENUM('started', 'completed', 'aborted') NOT NULL,
    bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
    ip VARCHAR(45) NULL,
    user_agent VARCHAR(255) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY ix_access_events_link (link_id, kind, status, created_at),
    KEY ix_access_events_recipient (recipient_id),
    KEY ix_access_events_created (created_at),
    CONSTRAINT fk_access_events_link FOREIGN KEY (link_id) REFERENCES share_links (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
