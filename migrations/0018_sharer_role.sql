-- A role between viewer and contributor: sees and shares every file, changes nothing.
ALTER TABLE space_grants
    MODIFY role ENUM('manager', 'contributor', 'viewer', 'owned_only', 'sharer') NOT NULL;
