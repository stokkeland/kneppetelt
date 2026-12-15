<?php

declare(strict_types=1);

namespace Kneppetelt\Sharing;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\UserError;
use Kneppetelt\Groups\GroupRepository;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;
use Kneppetelt\Users\UserService;

/**
 * Guest users (people outside the business who sign in to receive sensitive
 * files) and guest lists. See docs/design.md.
 *
 * Every guest is managed by one group, which gives the guest no access to its
 * spaces: guests only see what is shared with them. Admins manage all guests;
 * a group's managers manage the guests and guest lists of that group
 * (decision 7: contributors cannot create guests, only choose existing ones).
 */
final class GuestService
{
    public function __construct(
        private readonly Database $db,
        private readonly UserRepository $users,
        private readonly UserService $userService,
        private readonly GroupRepository $groups,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * Groups whose guests $user may manage.
     *
     * @return list<array{id: int, uuid: string, name: string, description: ?string}>
     */
    public function manageableGroups(User $user): array
    {
        if ($user->isAdmin()) {
            return array_map(
                static fn (array $g): array => ['id' => $g['id'], 'uuid' => $g['uuid'], 'name' => $g['name'], 'description' => $g['description']],
                $this->groups->all(),
            );
        }

        return $user->isCorp() ? $this->groups->managedBy($user->id) : [];
    }

    public function canManage(User $by, User $guest): bool
    {
        if (!$guest->isGuest()) {
            return false;
        }
        if ($by->isAdmin()) {
            return true;
        }

        return $guest->sponsorGroupId !== null && $this->groups->role($guest->sponsorGroupId, $by->id) === 'manager';
    }

    /**
     * Guests $user manages, with the group that looks after them. Admins see all
     * guests, also any whose group no longer exists (group is then null).
     *
     * @return list<array{user: User, group: ?string, group_uuid: ?string}>
     */
    public function guests(User $user): array
    {
        $where = '';
        $ids = [];
        if (!$user->isAdmin()) {
            $ids = array_map(static fn (array $g): int => $g['id'], $this->manageableGroups($user));
            if ($ids === []) {
                return [];
            }
            $where = 'AND u.sponsor_group_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        }
        $rows = $this->db->fetchAll(
            "SELECT u.*, g.name AS group_name, g.uuid AS group_uuid FROM users u LEFT JOIN user_groups g ON g.id = u.sponsor_group_id
             WHERE u.user_type = 'guest' {$where} ORDER BY u.email",
            $ids,
        );

        return array_map(static fn (array $r): array => [
            'user' => User::fromRow($r),
            'group' => $r['group_name'] === null ? null : (string) $r['group_name'],
            'group_uuid' => $r['group_uuid'] === null ? null : (string) $r['group_uuid'],
        ], $rows);
    }

    /**
     * Guests and guest lists a staff member may pick as recipients: those of
     * groups they belong to (any role); admins may pick all.
     *
     * @return array{guests: list<array{email: string, name: ?string}>, lists: list<array{uuid: string, name: string, members: int}>}
     */
    public function pickable(User $user): array
    {
        $where = $user->isAdmin() ? '1 = 1' : 'gm.user_id = ?';
        $params = $user->isAdmin() ? [] : [$user->id];
        $join = $user->isAdmin() ? '' : 'JOIN group_members gm ON gm.group_id = %s';

        $guests = $this->db->fetchAll(
            "SELECT DISTINCT u.email, u.display_name FROM users u " . sprintf($join, 'u.sponsor_group_id')
            . " WHERE u.user_type = 'guest' AND u.status <> 'disabled' AND {$where} ORDER BY u.email LIMIT 5000",
            $params,
        );
        $lists = $this->db->fetchAll(
            "SELECT DISTINCT l.uuid, l.name, (SELECT COUNT(*) FROM guest_list_members m WHERE m.list_id = l.id) AS members
             FROM guest_lists l " . sprintf($join, 'l.group_id') . " WHERE {$where} ORDER BY l.name",
            $params,
        );

        return [
            'guests' => array_map(static fn (array $r): array => [
                'email' => (string) $r['email'],
                'name' => $r['display_name'] === null ? null : (string) $r['display_name'],
            ], $guests),
            'lists' => array_map(static fn (array $r): array => [
                'uuid' => (string) $r['uuid'],
                'name' => (string) $r['name'],
                'members' => (int) $r['members'],
            ], $lists),
        ];
    }

    /** Invites a new guest, sponsored by a group $by manages. */
    public function create(User $by, string $email, string $name, string $groupUuid, Actor $actor): User
    {
        $group = $this->managedGroup($by, $groupUuid);
        $email = UserRepository::normalizeEmail($email);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new UserError('user.error.email');
        }
        if ($this->users->findByEmail($email) !== null) {
            throw new UserError('user.error.exists');
        }
        $name = trim($name);
        if (mb_strlen($name) > 200) {
            throw new UserError('user.error.name');
        }

        $guest = $this->users->insert($email, $name === '' ? null : $name, 'guest', 'invited');
        $this->users->update($guest->id, ['sponsor_group_id' => $group['id']]);
        $guest = $this->users->find($guest->id) ?? $guest;
        $this->audit->record($actor, 'guest.create', 'user', $guest->uuid, ['email' => $email, 'group' => $group['name']]);
        $this->userService->sendInvite($guest, $actor);

        return $guest;
    }

    /**
     * Hands a guest over to another group. $by must manage both groups (admins: any).
     * The guest leaves the old group's guest lists; links shared with them keep working.
     */
    public function move(User $by, User $guest, string $groupUuid, Actor $actor): void
    {
        $this->assertCanManage($by, $guest);
        $group = $this->managedGroup($by, $groupUuid);
        if ($guest->sponsorGroupId === $group['id']) {
            return;
        }
        $old = $guest->sponsorGroupId === null ? null : $this->groups->find($guest->sponsorGroupId);
        $this->db->transaction(function () use ($guest, $group): void {
            $this->users->update($guest->id, ['sponsor_group_id' => $group['id']]);
            $this->db->execute(
                'DELETE m FROM guest_list_members m JOIN guest_lists l ON l.id = m.list_id WHERE m.user_id = ? AND l.group_id <> ?',
                [$guest->id, $group['id']],
            );
        });
        $this->audit->record($actor, 'guest.move', 'user', $guest->uuid, [
            'email' => $guest->email, 'from' => $old['name'] ?? null, 'to' => $group['name'],
        ]);
    }

    public function setDisabled(User $by, User $guest, bool $disabled, Actor $actor): void
    {
        $this->assertCanManage($by, $guest);
        $this->userService->setDisabled($guest, $disabled, $actor);
    }

    public function resendInvite(User $by, User $guest, Actor $actor): void
    {
        $this->assertCanManage($by, $guest);
        $this->userService->sendInvite($guest, $actor);
    }

    // --- Guest lists ----------------------------------------------------------------

    /** @return list<array{uuid: string, name: string, group: string, members: list<array{uuid: string, email: string, name: ?string}>}> */
    public function lists(User $user): array
    {
        $out = [];
        foreach ($this->manageableGroups($user) as $group) {
            foreach ($this->db->fetchAll('SELECT id, uuid, name FROM guest_lists WHERE group_id = ? ORDER BY name', [$group['id']]) as $list) {
                $members = $this->db->fetchAll(
                    'SELECT u.uuid, u.email, u.display_name FROM guest_list_members m JOIN users u ON u.id = m.user_id
                     WHERE m.list_id = ? ORDER BY u.email',
                    [$list['id']],
                );
                $out[] = [
                    'uuid' => (string) $list['uuid'],
                    'name' => (string) $list['name'],
                    'group' => $group['name'],
                    'members' => array_map(static fn (array $m): array => [
                        'uuid' => (string) $m['uuid'], 'email' => (string) $m['email'],
                        'name' => $m['display_name'] === null ? null : (string) $m['display_name'],
                    ], $members),
                ];
            }
        }

        return $out;
    }

    public function createList(User $by, string $groupUuid, string $name, Actor $actor): void
    {
        $group = $this->managedGroup($by, $groupUuid);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new UserError('guest.error.list_name');
        }
        if ($this->db->fetchValue('SELECT 1 FROM guest_lists WHERE group_id = ? AND name = ?', [$group['id'], $name]) !== null) {
            throw new UserError('guest.error.list_exists');
        }
        $uuid = Crypto::uuid();
        $this->db->execute(
            'INSERT INTO guest_lists (uuid, group_id, name, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [$uuid, $group['id'], $name],
        );
        $this->audit->record($actor, 'guest_list.create', 'guest_list', $uuid, ['name' => $name, 'group' => $group['name']]);
    }

    public function deleteList(User $by, string $listUuid, Actor $actor): void
    {
        $list = $this->managedList($by, $listUuid);
        $this->db->execute('DELETE FROM guest_lists WHERE id = ?', [$list['id']]);
        $this->audit->record($actor, 'guest_list.delete', 'guest_list', $listUuid, ['name' => $list['name']]);
    }

    /** Adds a guest of the same group to a list. */
    public function addToList(User $by, string $listUuid, string $email, Actor $actor): void
    {
        $list = $this->managedList($by, $listUuid);
        $guest = $this->users->findByEmail($email);
        if ($guest === null || !$guest->isGuest() || $guest->sponsorGroupId !== (int) $list['group_id']) {
            throw new UserError('guest.error.not_group_guest');
        }
        $this->db->execute('INSERT IGNORE INTO guest_list_members (list_id, user_id) VALUES (?, ?)', [$list['id'], $guest->id]);
        $this->audit->record($actor, 'guest_list.add', 'guest_list', $listUuid, ['email' => $guest->email]);
    }

    public function removeFromList(User $by, string $listUuid, string $userUuid, Actor $actor): void
    {
        $list = $this->managedList($by, $listUuid);
        $guest = $this->users->findByUuid($userUuid) ?? throw new UserError('guest.error.not_group_guest');
        $this->db->execute('DELETE FROM guest_list_members WHERE list_id = ? AND user_id = ?', [$list['id'], $guest->id]);
        $this->audit->record($actor, 'guest_list.remove', 'guest_list', $listUuid, ['email' => $guest->email]);
    }

    /** @return array{id: int, uuid: string, name: string, description: ?string} */
    private function managedGroup(User $by, string $groupUuid): array
    {
        foreach ($this->manageableGroups($by) as $group) {
            if ($group['uuid'] === $groupUuid) {
                return $group;
            }
        }

        throw new UserError('files.error.forbidden');
    }

    /** @return array<string, mixed> */
    private function managedList(User $by, string $listUuid): array
    {
        $list = $this->db->fetchOne('SELECT * FROM guest_lists WHERE uuid = ?', [$listUuid]) ?? throw new UserError('guest.error.no_list');
        $ids = array_map(static fn (array $g): int => $g['id'], $this->manageableGroups($by));
        if (!in_array((int) $list['group_id'], $ids, true)) {
            throw new UserError('files.error.forbidden');
        }

        return $list;
    }

    private function assertCanManage(User $by, User $guest): void
    {
        if (!$this->canManage($by, $guest)) {
            throw new UserError('files.error.forbidden');
        }
    }
}
