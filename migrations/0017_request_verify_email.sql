-- Upload requests by email can ask each person to confirm a code sent to their address, as
-- share links do. Requests that are already open stay as they are.
ALTER TABLE upload_requests
    ADD COLUMN verify_email TINYINT(1) NOT NULL DEFAULT 0 AFTER mode;
