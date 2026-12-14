-- Spaces whose folder also receives files from outside Kneppetelt (for example
-- over SFTP). Their managers may then pick up new files from the file browser.

ALTER TABLE spaces ADD COLUMN external_uploads TINYINT(1) NOT NULL DEFAULT 0 AFTER archived_at;
