-- The role moves from the membership to the space's grant: a group has one role in each
-- space. Memberships keep only who manages the group itself. 0014 converts the data and
-- 0015 removes the old values.
ALTER TABLE space_grants
    ADD COLUMN role ENUM('manager', 'contributor', 'viewer', 'owned_only') NULL AFTER group_id;
ALTER TABLE group_members
    MODIFY role ENUM('manager', 'contributor', 'viewer', 'owned_only', 'member') NOT NULL;
