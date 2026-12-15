<?php

declare(strict_types=1);

namespace Kneppetelt\Files;

use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;
use Kneppetelt\Users\User;

/** Reads and writes `spaces` and `space_grants`. Rules live in {@see SpaceService}. */
final class SpaceRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function find(int $id): ?Space
    {
        $row = $this->db->fetchOne('SELECT * FROM spaces WHERE id = ?', [$id]);

        return $row === null ? null : Space::fromRow($row);
    }

    public function findByUuid(string $uuid): ?Space
    {
        $row = $this->db->fetchOne('SELECT * FROM spaces WHERE uuid = ?', [$uuid]);

        return $row === null ? null : Space::fromRow($row);
    }

    public function findBySlug(string $slug): ?Space
    {
        $row = $this->db->fetchOne('SELECT * FROM spaces WHERE slug = ?', [$slug]);

        return $row === null ? null : Space::fromRow($row);
    }

    /** @return list<Space> */
    public function all(bool $includeArchived = false): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM spaces' . ($includeArchived ? '' : ' WHERE archived_at IS NULL') . ' ORDER BY name');

        return array_map(Space::fromRow(...), $rows);
    }

    /** @return list<Space> spaces on one storage */
    public function onStorage(int $storageId): array
    {
        return array_map(Space::fromRow(...), $this->db->fetchAll('SELECT * FROM spaces WHERE storage_id = ?', [$storageId]));
    }

    /**
     * Spaces a user can open, with the roles they hold in each (admins: all spaces, role "admin").
     *
     * @return list<array{space: Space, roles: list<string>}>
     */
    public function accessibleBy(User $user): array
    {
        if ($user->isAdmin()) {
            return array_map(static fn (Space $s): array => ['space' => $s, 'roles' => ['admin']], $this->all());
        }

        $rows = $this->db->fetchAll(
            'SELECT s.*, GROUP_CONCAT(DISTINCT sg.role) AS roles
             FROM spaces s
             JOIN space_grants sg ON sg.space_id = s.id
             JOIN group_members gm ON gm.group_id = sg.group_id AND gm.user_id = ?
             WHERE s.archived_at IS NULL
             GROUP BY s.id
             ORDER BY s.name',
            [$user->id],
        );

        return array_map(static fn (array $row): array => [
            'space' => Space::fromRow($row),
            'roles' => Policy::effective(explode(',', (string) $row['roles'])),
        ], $rows);
    }

    /** @param array<string, mixed> $values */
    public function insert(array $values): Space
    {
        $this->db->execute(
            'INSERT INTO spaces (uuid, slug, name, description, storage_id, root_path, kind, classification, quota_bytes, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [
                Crypto::uuid(), $values['slug'], $values['name'], $values['description'], $values['storage_id'],
                $values['root_path'], $values['kind'], $values['classification'], $values['quota_bytes'],
            ],
        );

        return $this->find((int) $this->db->pdo()->lastInsertId()) ?? throw new \RuntimeException('Space insert failed.');
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $allowed = ['name', 'description', 'classification', 'quota_bytes', 'quota_warned_percent', 'archived_at',
            'external_uploads', 'default_expiry_days',
            'default_link_ttl_days', 'max_link_ttl_days'];
        $sets = [];
        $params = [];
        foreach ($values as $column => $value) {
            if (!in_array($column, $allowed, true)) {
                throw new \InvalidArgumentException("Column {$column} cannot be updated.");
            }
            $sets[] = "{$column} = ?";
            $params[] = $value;
        }
        if ($sets !== []) {
            $params[] = $id;
            $this->db->execute('UPDATE spaces SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE id = ?', $params);
        }
    }

    /** Bytes used by files, including those in the trash (until purged). */
    public function usedBytes(Space $space): int
    {
        return (int) $this->db->fetchValue('SELECT COALESCE(SUM(size), 0) FROM items WHERE space_id = ? AND is_folder = 0', [$space->id]);
    }

    /** @return list<array{id: int, uuid: string, name: string, role: string}> groups with access, and their role */
    public function grantedGroups(Space $space): array
    {
        $rows = $this->db->fetchAll(
            'SELECT g.id, g.uuid, g.name, sg.role FROM space_grants sg JOIN user_groups g ON g.id = sg.group_id
             WHERE sg.space_id = ? ORDER BY g.name',
            [$space->id],
        );

        return array_map(
            static fn (array $r): array => [
                'id' => (int) $r['id'], 'uuid' => (string) $r['uuid'], 'name' => (string) $r['name'], 'role' => (string) $r['role'],
            ],
            $rows,
        );
    }

    /** The group's role in the space, or null when it has no access. */
    public function grantedRole(Space $space, int $groupId): ?string
    {
        $role = $this->db->fetchValue('SELECT role FROM space_grants WHERE space_id = ? AND group_id = ?', [$space->id, $groupId]);

        return $role === null ? null : (string) $role;
    }

    /** Gives a group access with $role, or changes its role. */
    public function grant(Space $space, int $groupId, string $role): void
    {
        $this->db->execute(
            'INSERT INTO space_grants (space_id, group_id, role, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE role = VALUES(role)',
            [$space->id, $groupId, $role],
        );
    }

    public function revoke(Space $space, int $groupId): bool
    {
        return $this->db->execute('DELETE FROM space_grants WHERE space_id = ? AND group_id = ?', [$space->id, $groupId]) === 1;
    }

    /**
     * Users who should hear about a space: members of the groups with the manager role in it.
     *
     * @return list<array{email: string, name: ?string}>
     */
    public function managers(Space $space): array
    {
        $rows = $this->db->fetchAll(
            "SELECT DISTINCT u.email, u.display_name FROM space_grants sg
             JOIN group_members gm ON gm.group_id = sg.group_id
             JOIN users u ON u.id = gm.user_id AND u.status = 'active'
             WHERE sg.space_id = ? AND sg.role = 'manager'",
            [$space->id],
        );

        return array_map(static fn (array $r): array => [
            'email' => (string) $r['email'],
            'name' => $r['display_name'] === null ? null : (string) $r['display_name'],
        ], $rows);
    }
}
