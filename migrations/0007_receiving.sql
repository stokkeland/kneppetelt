-- 0007: receiving files: upload requests and their recipients.
-- See docs/plan/03-data-model.md ("Incoming") and 05-sharing-and-receiving.md.
-- Never edit this file once released: add a new migration instead.

-- Permission to upload into an inbox space, for a limited time. Each request
-- gets its own folder in the inbox, so uploads from different requests never mix.
CREATE TABLE upload_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    space_id BIGINT UNSIGNED NOT NULL,
    folder_id BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    mode ENUM('guest', 'token', 'public') NOT NULL,
    classification ENUM('standard', 'sensitive') NOT NULL,
    title VARCHAR(200) NOT NULL,
    message TEXT NULL,
    expires_at DATETIME NOT NULL,
    max_files INT UNSIGNED NULL,
    max_bytes_total BIGINT UNSIGNED NULL,
    max_file_bytes BIGINT UNSIGNED NULL,
    -- Comma-separated, lower-case, without dots: "pdf,docx,jpg". NULL = any.
    allowed_extensions VARCHAR(500) NULL,
    public_token_hash CHAR(64) NULL,
    public_token_enc TEXT NULL,
    ended_at DATETIME NULL,
    ended_reason ENUM('expired', 'closed') NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_upload_requests_uuid (uuid),
    UNIQUE KEY uq_upload_requests_public_token (public_token_hash),
    KEY ix_upload_requests_creator (created_by),
    KEY ix_upload_requests_live (ended_at, expires_at),
    CONSTRAINT fk_upload_requests_space FOREIGN KEY (space_id) REFERENCES spaces (id),
    CONSTRAINT fk_upload_requests_folder FOREIGN KEY (folder_id) REFERENCES items (id),
    CONSTRAINT fk_upload_requests_creator FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE upload_request_recipients (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) NOT NULL,
    request_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    email VARCHAR(254) NOT NULL,
    name VARCHAR(200) NULL,
    token_hash CHAR(64) NOT NULL,
    token_enc TEXT NULL,
    last_access_at DATETIME NULL,
    revoked_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_upload_request_recipients_uuid (uuid),
    UNIQUE KEY uq_upload_request_recipients_token (token_hash),
    KEY ix_upload_request_recipients_request (request_id),
    KEY ix_upload_request_recipients_user (user_id),
    CONSTRAINT fk_urr_request FOREIGN KEY (request_id) REFERENCES upload_requests (id) ON DELETE CASCADE,
    CONSTRAINT fk_urr_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Files received through a request: who asked for them (so "own files only"
-- users see what arrives for them), which request, which recipient, and
-- whether the requester has been told.
ALTER TABLE items
    ADD COLUMN received_for_user_id BIGINT UNSIGNED NULL AFTER uploaded_by_user_id,
    ADD COLUMN received_via_request_id BIGINT UNSIGNED NULL AFTER received_for_user_id,
    ADD COLUMN received_from_recipient_id BIGINT UNSIGNED NULL AFTER received_via_request_id,
    ADD COLUMN received_notified_at DATETIME NULL AFTER received_from_recipient_id,
    ADD KEY ix_items_received_for (received_for_user_id),
    ADD KEY ix_items_request (received_via_request_id, received_notified_at);

-- Uploads by people without an account are tied to their browser session
-- (a keyed hash), not to a user.
ALTER TABLE upload_sessions
    MODIFY COLUMN user_id BIGINT UNSIGNED NULL,
    ADD COLUMN request_id BIGINT UNSIGNED NULL AFTER user_id,
    ADD COLUMN recipient_id BIGINT UNSIGNED NULL AFTER request_id,
    ADD COLUMN owner_hash CHAR(64) NULL AFTER recipient_id;
