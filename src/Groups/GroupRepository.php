<?php

declare(strict_types=1);

namespace Kneppetelt\Groups;

use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;

/**
 * Reads and writes `user_groups` and `group_members`. Rules live in {@see GroupService}.
 *
 * Groups are plain arrays: {id, uuid, name, description}.
 */
final class GroupRepository
{
    /**
     * A member's role in the group itself: a manager looks after its members and guests.
     * What the group may do with files is set per space (Files\Policy::ROLES).
     */
    public const ROLES = ['member', 'manager'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array{id: int, uuid: string, name: string, description: ?string}|null */
    public function findByUuid(string $uuid): ?array
    {
        return self::shape($this->db->fetchOne('SELECT id, uuid, name, description FROM user_groups WHERE uuid = ?', [$uuid]));
    }

    /** @return array{id: int, uuid: string, name: string, description: ?string}|null */
    public function find(int $id): ?array
    {
        return self::shape($this->db->fetchOne('SELECT id, uuid, name, description FROM user_groups WHERE id = ?', [$id]));
    }

    /** @return array{id: int, uuid: string, name: string, description: ?string}|null */
    public function findByName(string $name): ?array
    {
        return self::shape($this->db->fetchOne('SELECT id, uuid, name, description FROM user_groups WHERE name = ?', [$name]));
    }

    /** @return list<array{id: int, uuid: string, name: string, description: ?string, members: int, spaces: int}> */
    public function all(): array
    {
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'uuid' => (string) $r['uuid'], 'name' => (string) $r['name'],
            'description' => $r['description'] === null ? null : (string) $r['description'],
            'members' => (int) $r['members'], 'spaces' => (int) $r['spaces'],
        ], $this->db->fetchAll(
            'SELECT g.id, g.uuid, g.name, g.description,
                    (SELECT COUNT(*) FROM group_members m WHERE m.group_id = g.id) AS members,
                    (SELECT COUNT(*) FROM space_grants s WHERE s.group_id = g.id) AS spaces
             FROM user_groups g ORDER BY g.name',
        ));
    }

    /** @return list<array{id: int, uuid: string, name: string, description: ?string}> groups where $userId is a manager */
    public function managedBy(int $userId): array
    {
        return array_map(
            static fn (array $r): array => self::shape($r) ?? throw new \LogicException(),
            $this->db->fetchAll(
                "SELECT g.id, g.uuid, g.name, g.description FROM user_groups g
                 JOIN group_members m ON m.group_id = g.id AND m.user_id = ? AND m.role = 'manager' ORDER BY g.name",
                [$userId],
            ),
        );
    }

    public function insert(string $name, ?string $description): int
    {
        $this->db->execute(
            'INSERT INTO user_groups (uuid, name, description, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [Crypto::uuid(), $name, $description],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function update(int $id, string $name, ?string $description): void
    {
        $this->db->execute('UPDATE user_groups SET name = ?, description = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?', [$name, $description, $id]);
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM user_groups WHERE id = ?', [$id]);
    }

    /** @return list<array{user_id: int, uuid: string, email: string, name: ?string, status: string, role: string}> */
    public function members(int $groupId): array
    {
        return array_map(static fn (array $r): array => [
            'user_id' => (int) $r['user_id'], 'uuid' => (string) $r['uuid'], 'email' => (string) $r['email'],
            'name' => $r['display_name'] === null ? null : (string) $r['display_name'],
            'status' => (string) $r['status'], 'role' => (string) $r['role'],
        ], $this->db->fetchAll(
            'SELECT m.user_id, u.uuid, u.email, u.display_name, u.status, m.role FROM group_members m
             JOIN users u ON u.id = m.user_id WHERE m.group_id = ? ORDER BY u.email',
            [$groupId],
        ));
    }

    public function role(int $groupId, int $userId): ?string
    {
        $role = $this->db->fetchValue('SELECT role FROM group_members WHERE group_id = ? AND user_id = ?', [$groupId, $userId]);

        return $role === null ? null : (string) $role;
    }

    public function setMember(int $groupId, int $userId, string $role): void
    {
        $this->db->execute(
            'INSERT INTO group_members (group_id, user_id, role, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE role = VALUES(role), updated_at = UTC_TIMESTAMP()',
            [$groupId, $userId, $role],
        );
    }

    public function removeMember(int $groupId, int $userId): void
    {
        $this->db->execute('DELETE FROM group_members WHERE group_id = ? AND user_id = ?', [$groupId, $userId]);
    }

    public function countManagers(int $groupId): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM group_members WHERE group_id = ? AND role = 'manager'", [$groupId]);
    }

    /** Guests managed by the group, disabled ones included. */
    public function countGuests(int $groupId): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM users WHERE user_type = 'guest' AND sponsor_group_id = ?", [$groupId]);
    }

    /** @return list<array{id: int, uuid: string, name: string, slug: string, role: string}> spaces granted to a group, with its role */
    public function spaces(int $groupId): array
    {
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'uuid' => (string) $r['uuid'], 'name' => (string) $r['name'], 'slug' => (string) $r['slug'],
            'role' => (string) $r['role'],
        ], $this->db->fetchAll(
            'SELECT s.id, s.uuid, s.name, s.slug, g.role FROM space_grants g JOIN spaces s ON s.id = g.space_id WHERE g.group_id = ? ORDER BY s.name',
            [$groupId],
        ));
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array{id: int, uuid: string, name: string, description: ?string}|null
     */
    private static function shape(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'uuid' => (string) $row['uuid'],
            'name' => (string) $row['name'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
        ];
    }
}
