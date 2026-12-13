-- 0005: each user's time zone for showing dates. NULL = use the browser's.
-- All stored times stay UTC. Never edit this file once released.

ALTER TABLE users ADD COLUMN timezone VARCHAR(64) NULL AFTER locale;
