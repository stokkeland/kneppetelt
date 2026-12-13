-- 0003: audit log, mail queue, cron task state.
-- See docs/plan/03-data-model.md ("Records") and 07-operations.md ("Cron").
-- Never edit this file once released: add a new migration instead.

-- Append-only audit log. Each row's hash covers its content and the previous
-- row's hash (SHA3-256), so editing or deleting a row breaks the chain and is
-- detected by `bin/kneppetelt audit:verify`.
CREATE TABLE audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    occurred_at DATETIME(6) NOT NULL,
    actor_type ENUM('user', 'cli', 'cron', 'system', 'anonymous') NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    -- Email at the time of the action, kept even if the user is renamed.
    actor_label VARCHAR(254) NULL,
    ip VARCHAR(45) NULL,
    user_agent VARCHAR(255) NULL,
    action VARCHAR(100) NOT NULL,
    subject_type VARCHAR(50) NULL,
    subject_id VARCHAR(64) NULL,
    details LONGTEXT NOT NULL DEFAULT '{}' CHECK (JSON_VALID(details)),
    prev_hash CHAR(64) NOT NULL,
    row_hash CHAR(64) NOT NULL,
    KEY ix_audit_occurred (occurred_at),
    KEY ix_audit_action (action),
    KEY ix_audit_actor (actor_user_id),
    KEY ix_audit_subject (subject_type, subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Outgoing email. Rows are sent by `bin/kneppetelt cron`, or straight away for
-- urgent messages such as login codes.
CREATE TABLE mail_queue (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    to_email VARCHAR(254) NOT NULL,
    to_name VARCHAR(200) NULL,
    template VARCHAR(100) NOT NULL,
    subject VARCHAR(255) NOT NULL,
    body_text LONGTEXT NOT NULL,
    body_html LONGTEXT NOT NULL,
    status ENUM('pending', 'sending', 'sent', 'failed') NOT NULL DEFAULT 'pending',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME NOT NULL,
    last_error VARCHAR(1000) NULL,
    provider VARCHAR(50) NULL,
    provider_message_id VARCHAR(255) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    sent_at DATETIME NULL,
    KEY ix_mail_queue_due (status, next_attempt_at),
    KEY ix_mail_queue_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- When each cron task last ran, and how it went.
CREATE TABLE cron_state (
    task VARCHAR(100) NOT NULL PRIMARY KEY,
    last_started_at DATETIME NULL,
    last_finished_at DATETIME NULL,
    last_status ENUM('ok', 'failed') NULL,
    last_message VARCHAR(1000) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
