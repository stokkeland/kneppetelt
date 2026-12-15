<?php

declare(strict_types=1);

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;

/**
 * Converts roles per membership into roles per space grant, without changing what anyone
 * may do:
 *
 * - A group whose members all had one role gets that role in its spaces.
 * - A group with mixed roles keeps all its members and gets the weakest of them. Members
 *   with a stronger role also join a new group, such as "Accounting – Managers", with that
 *   role in the same spaces. The strongest role counts, so the result is the same.
 * - "Viewer" and "own files only" cannot be ordered (each allows something the other does
 *   not). A group with both loses its own access, and every role gets a new group.
 * - Managers of the old group manage the new ones too.
 * - Automatic-account rules are converted in the same way.
 *
 * Safe to run again if it was interrupted: everything is one transaction, and a converted
 * group has no grant without a role.
 */
return static function (Database $db): void {
    $suffixes = ['manager' => 'Managers', 'contributor' => 'Contributors', 'viewer' => 'Viewers', 'owned_only' => 'Own files only'];

    $log = $db->transaction(static function (Database $db) use ($suffixes): array {
        $log = [];
        $rules = [];
        foreach ($db->fetchAll('SELECT id, default_groups FROM provisioning_rules') as $row) {
            $entries = json_decode((string) $row['default_groups'], true);
            $rules[(int) $row['id']] = is_array($entries) ? $entries : [];
        }

        /** @var array<int, array<string, int>> $split old group id => role => new group id */
        $split = [];
        $groups = $db->fetchAll(
            'SELECT g.id, g.uuid, g.name FROM user_groups g
             WHERE EXISTS (SELECT 1 FROM space_grants s WHERE s.group_id = g.id AND s.role IS NULL) ORDER BY g.id',
        );
        foreach ($groups as $group) {
            $id = (int) $group['id'];
            $members = $db->fetchAll('SELECT user_id, role FROM group_members WHERE group_id = ?', [$id]);
            $roles = array_column($members, 'role');
            foreach ($rules as $entries) {
                foreach ($entries as $entry) {
                    if ((int) ($entry['group_id'] ?? 0) === $id) {
                        $roles[] = $entry['role'] ?? '';
                    }
                }
            }
            // Weakest first.
            $present = array_values(array_intersect(['viewer', 'owned_only', 'contributor', 'manager'], $roles));
            $unordered = in_array('viewer', $present, true) && in_array('owned_only', $present, true);
            $base = $unordered ? null : ($present[0] ?? 'viewer');

            $created = [];
            foreach ($present as $role) {
                if ($role === $base) {
                    continue;
                }
                $stem = mb_substr((string) $group['name'], 0, 75) . ' – ' . $suffixes[$role];
                $name = $stem;
                for ($n = 2; $db->fetchValue('SELECT 1 FROM user_groups WHERE name = ?', [$name]) !== null; $n++) {
                    $name = $stem . ' ' . $n;
                }
                $db->execute(
                    'INSERT INTO user_groups (uuid, name, description, created_at, updated_at) VALUES (?, ?, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                    [Crypto::uuid(), $name],
                );
                $newId = (int) $db->pdo()->lastInsertId();
                $split[$id][$role] = $newId;
                $created[$name] = $role;
                $db->execute(
                    'INSERT INTO space_grants (space_id, group_id, role, created_at)
                     SELECT space_id, ?, ?, UTC_TIMESTAMP() FROM space_grants WHERE group_id = ?',
                    [$newId, $role, $id],
                );
                foreach ($members as $member) {
                    if ($member['role'] === $role || $member['role'] === 'manager') {
                        $db->execute(
                            'INSERT INTO group_members (group_id, user_id, role, created_at, updated_at)
                             VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                            [$newId, $member['user_id'], $member['role'] === 'manager' ? 'manager' : 'member'],
                        );
                    }
                }
            }

            if ($base === null) {
                $db->execute('DELETE FROM space_grants WHERE group_id = ?', [$id]);
            } else {
                $db->execute('UPDATE space_grants SET role = ? WHERE group_id = ?', [$base, $id]);
            }
            $log[] = ['uuid' => (string) $group['uuid'], 'details' => ['group' => $group['name'], 'role' => $base, 'new_groups' => $created]];
        }

        $db->execute("UPDATE group_members SET role = 'member' WHERE role <> 'manager'");

        foreach ($rules as $ruleId => $entries) {
            $converted = [];
            foreach ($entries as $entry) {
                $id = (int) ($entry['group_id'] ?? 0);
                $role = (string) ($entry['role'] ?? '');
                $membership = $role === 'manager' ? 'manager' : 'member';
                $converted[] = ['group_id' => $id, 'role' => $membership];
                foreach ($split[$id] ?? [] as $newRole => $newId) {
                    if ($newRole === $role || $role === 'manager') {
                        $converted[] = ['group_id' => $newId, 'role' => $membership];
                    }
                }
            }
            $db->execute('UPDATE provisioning_rules SET default_groups = ? WHERE id = ?', [json_encode($converted), $ruleId]);
        }

        return $log;
    });

    // After the commit: the audit log refuses to write inside a transaction.
    $audit = new AuditLog($db);
    foreach ($log as $entry) {
        $audit->record(Actor::cli(), 'group.roles_converted', 'group', $entry['uuid'], $entry['details']);
    }
};
