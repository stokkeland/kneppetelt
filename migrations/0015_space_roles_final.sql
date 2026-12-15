-- After 0014 every grant has a role, and every membership is "member" or "manager".
ALTER TABLE space_grants
    MODIFY role ENUM('manager', 'contributor', 'viewer', 'owned_only') NOT NULL;
ALTER TABLE group_members
    MODIFY role ENUM('member', 'manager') NOT NULL DEFAULT 'member';
