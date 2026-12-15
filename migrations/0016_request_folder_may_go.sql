-- A request's folder could never be removed for good: the link from upload_requests blocked
-- it, and the failed delete stopped the whole trash purge. The request now just forgets a
-- folder that is gone.
ALTER TABLE upload_requests
    DROP FOREIGN KEY fk_upload_requests_folder;
ALTER TABLE upload_requests
    MODIFY folder_id BIGINT UNSIGNED NULL;
ALTER TABLE upload_requests
    ADD CONSTRAINT fk_upload_requests_folder_item FOREIGN KEY (folder_id) REFERENCES items (id) ON DELETE SET NULL;
