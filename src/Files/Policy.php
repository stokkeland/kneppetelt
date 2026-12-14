<?php

declare(strict_types=1);

namespace Kneppetelt\Files;

use Kneppetelt\Core\Database;
use Kneppetelt\Users\User;

/**
 * Who may do what in a space. The single place for these decisions: the web
 * UI, the API and the CLI all ask here. The matrix below is the reference;
 * docs/design.md explains the model.
 *
 * A user's roles in a space come from their memberships in the groups granted
 * that space. Roles add up: a viewer in one group and owned_only in another
 * has the rights of both. Admins may do everything.
 *
 * | Action          | viewer | owned_only | contributor | manager | admin |
 * |-----------------|--------|------------|-------------|---------|-------|
 * | list / view     | all    | own        | all         | all     | all   |
 * | download        | all    | own        | all         | all     | all   |
 * | upload, mkdir   | -      | yes (1)    | yes         | yes     | yes   |
 * | modify (2)      | -      | own        | all         | all     | all   |
 * | raise sensitive | -      | own        | all         | all     | all   |
 * | lower sensitive | -      | -          | -           | yes     | yes   |
 * | trash / restore | -      | own        | all         | all     | all   |
 * | share (links)   | -      | own        | all         | all     | all   |
 * | manage others'  | -      | -          | -           | yes     | yes   |
 * |   links         |        |            |             |         |       |
 * | pick up SFTP    | -      | -          | -           | yes (3) | yes   |
 * |   files         |        |            |             |         |       |
 *
 * (1) at the space root or into the user's own folders.
 * "Own" also covers files received through the user's own upload requests.
 * (2) rename, move away, delete.
 * (3) only in spaces marked for external uploads (SpaceService::pickUp).
 */
final class Policy
{
    public const LIST = 'list';
    public const VIEW = 'view';
    public const UPLOAD = 'upload';
    public const MODIFY = 'modify';
    public const RAISE = 'raise_classification';
    public const LOWER = 'lower_classification';
    public const TRASH = 'trash';
    public const SHARE = 'share';
    public const MANAGE_LINKS = 'manage_links';
    /** Pick up files added to the space's folder from outside (SFTP). Managers and admins. */
    public const PICK_UP = 'pick_up';

    /** @var array<string, list<string>> cache of roles per "user:space" */
    private array $roles = [];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The roles $user holds in $space ("admin" for administrators).
     *
     * @return list<string>
     */
    public function roles(User $user, Space $space): array
    {
        if ($user->isAdmin()) {
            return ['admin'];
        }
        if (!$user->isActive() || !$user->isCorp() || $space->archivedAt !== null) {
            return [];
        }

        $key = $user->id . ':' . $space->id;
        if (!isset($this->roles[$key])) {
            $rows = $this->db->fetchAll(
                'SELECT DISTINCT gm.role FROM space_grants sg JOIN group_members gm ON gm.group_id = sg.group_id
                 WHERE sg.space_id = ? AND gm.user_id = ?',
                [$space->id, $user->id],
            );
            $this->roles[$key] = array_map(static fn (array $r): string => (string) $r['role'], $rows);
        }

        return $this->roles[$key];
    }

    public function canOpen(User $user, Space $space): bool
    {
        return $this->roles($user, $space) !== [];
    }

    /** True if $user sees everything in the space (not just their own items). */
    public function seesAll(User $user, Space $space): bool
    {
        return array_intersect($this->roles($user, $space), ['admin', 'manager', 'contributor', 'viewer']) !== [];
    }

    /**
     * May $user do $action in $space, on $item (or at the space root / in the
     * folder $item when uploading)?
     */
    public function can(User $user, string $action, Space $space, ?Item $item = null): bool
    {
        $roles = $this->roles($user, $space);
        if ($roles === []) {
            return false;
        }
        if (in_array('admin', $roles, true)) {
            return true;
        }

        $full = array_intersect($roles, ['manager', 'contributor']) !== [];
        $viewer = in_array('viewer', $roles, true);
        $ownedOnly = in_array('owned_only', $roles, true);
        // Own: uploaded by the user, or received through an upload request they made.
        $own = $item !== null && ($item->uploadedBy === $user->id || $item->receivedFor === $user->id);

        return match ($action) {
            self::LIST, self::VIEW => $full || $viewer || ($ownedOnly && ($item === null || $own)),
            self::UPLOAD => $full || ($ownedOnly && ($item === null || $own)),
            self::MODIFY, self::RAISE, self::SHARE => $item !== null && ($full || ($ownedOnly && $own)),
            self::MANAGE_LINKS, self::PICK_UP => in_array('manager', $roles, true),
            // No item: may open the trash list (owned_only users then see only their own).
            self::TRASH => $full || ($ownedOnly && ($item === null || $own)),
            self::LOWER => in_array('manager', $roles, true),
            default => false,
        };
    }
}
