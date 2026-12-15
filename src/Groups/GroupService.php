<?php

declare(strict_types=1);

namespace Kneppetelt\Groups;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Auth\Sso\ProviderService;
use Kneppetelt\Core\UserError;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;

/**
 * Groups and memberships. See docs/design.md.
 *
 * Admins manage every group. A group's managers may add, change and remove
 * members of that group (staff only), but not create groups or grant spaces.
 * What members may do with files is the group's role in each space, not theirs.
 */
final class GroupService
{
    public function __construct(
        private readonly GroupRepository $groups,
        private readonly UserRepository $users,
        private readonly ProviderService $providers,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * May $user manage the members of $group?
     *
     * @param array{id: int, uuid: string, name: string, description: ?string} $group
     */
    public function canManage(User $user, array $group): bool
    {
        return $user->isAdmin() || ($user->isActive() && $this->groups->role($group['id'], $user->id) === 'manager');
    }

    /** @return array{id: int, uuid: string, name: string, description: ?string} */
    public function create(string $name, string $description, Actor $actor): array
    {
        [$name, $description] = $this->clean($name, $description);
        if ($this->groups->findByName($name) !== null) {
            throw new UserError('group.error.name_taken');
        }
        $id = $this->groups->insert($name, $description);
        $group = $this->groups->find($id) ?? throw new \RuntimeException('Group insert failed.');
        $this->audit->record($actor, 'group.create', 'group', $group['uuid'], ['name' => $name]);

        return $group;
    }

    /** @param array{id: int, uuid: string, name: string, description: ?string} $group */
    public function update(array $group, string $name, string $description, Actor $actor): void
    {
        [$name, $description] = $this->clean($name, $description);
        $other = $this->groups->findByName($name);
        if ($other !== null && $other['id'] !== $group['id']) {
            throw new UserError('group.error.name_taken');
        }
        $this->groups->update($group['id'], $name, $description);
        $this->audit->record($actor, 'group.update', 'group', $group['uuid'], ['from' => $group['name'], 'to' => $name]);
    }

    /**
     * Deletes a group and the access it gave, and takes it out of the automatic-account rules.
     *
     * @param array{id: int, uuid: string, name: string, description: ?string} $group
     * @return int how many automatic-account rules named the group
     */
    public function delete(array $group, Actor $actor): int
    {
        $guests = $this->groups->countGuests($group['id']);
        if ($guests > 0) {
            // Someone must look after them: move them to another group first.
            throw new UserError('group.error.has_guests', ['count' => $guests]);
        }
        $rules = $this->providers->forgetGroup($group['id']);
        $this->groups->delete($group['id']);
        $this->audit->record($actor, 'group.delete', 'group', $group['uuid'], ['name' => $group['name'], 'sso_rules_changed' => $rules]);

        return $rules;
    }

    /**
     * Adds a member, or changes their role in the group (member or manager). $by is null for the local command line.
     *
     * @param array{id: int, uuid: string, name: string, description: ?string} $group
     */
    public function setMember(?User $by, array $group, string $email, string $role, Actor $actor): void
    {
        if ($by !== null && !$this->canManage($by, $group)) {
            throw new UserError('files.error.forbidden');
        }
        if (!in_array($role, GroupRepository::ROLES, true)) {
            throw new UserError('group.error.role');
        }
        $user = $this->users->findByEmail($email);
        if ($user === null || !$user->isCorp()) {
            throw new UserError('group.error.no_such_staff');
        }
        $old = $this->groups->role($group['id'], $user->id);
        if ($old === $role) {
            return;
        }
        if ($old === 'manager' && $this->groups->countManagers($group['id']) <= 1 && $by !== null && !$by->isAdmin()) {
            // Only an admin may leave a group without managers.
            throw new UserError('group.error.last_manager');
        }

        $this->groups->setMember($group['id'], $user->id, $role);
        $this->audit->record($actor, $old === null ? 'group.member_add' : 'group.member_role', 'group', $group['uuid'], [
            'group' => $group['name'], 'user' => $user->email, 'from' => $old, 'to' => $role,
        ]);
    }

    /** @param array{id: int, uuid: string, name: string, description: ?string} $group */
    public function removeMember(?User $by, array $group, string $userUuid, Actor $actor): void
    {
        if ($by !== null && !$this->canManage($by, $group)) {
            throw new UserError('files.error.forbidden');
        }
        $user = $this->users->findByUuid($userUuid) ?? throw new UserError('group.error.no_such_staff');
        $old = $this->groups->role($group['id'], $user->id);
        if ($old === null) {
            return;
        }
        if ($old === 'manager' && $this->groups->countManagers($group['id']) <= 1 && $by !== null && !$by->isAdmin()) {
            throw new UserError('group.error.last_manager');
        }

        $this->groups->removeMember($group['id'], $user->id);
        $this->audit->record($actor, 'group.member_remove', 'group', $group['uuid'], [
            'group' => $group['name'], 'user' => $user->email, 'role' => $old,
        ]);
    }

    /** @return array{0: string, 1: ?string} */
    private function clean(string $name, string $description): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new UserError('group.error.name');
        }
        $description = trim($description);

        return [$name, $description === '' ? null : mb_substr($description, 0, 500)];
    }
}
