-- File expiry: files move to the trash on their expiry date (NULL = never), and
-- the trash purge removes them later. Spaces can override the site default.

ALTER TABLE items
    ADD COLUMN expires_at DATETIME NULL AFTER scanned_at,
    ADD COLUMN expiry_warned_at DATETIME NULL AFTER expires_at,
    ADD KEY ix_items_expires (deleted_at, expires_at);

ALTER TABLE spaces ADD COLUMN default_expiry_days INT UNSIGNED NULL AFTER external_uploads;

-- Files that exist before this upgrade get the default 60 days from now, never
-- from their upload date: otherwise older files would go to the trash at once.
UPDATE items SET expires_at = UTC_TIMESTAMP() + INTERVAL 60 DAY WHERE is_folder = 0 AND deleted_at IS NULL;
