<?php

declare(strict_types=1);

namespace Kneppetelt\Sharing;

use Kneppetelt\Core\Database;
use Kneppetelt\Core\UserError;
use Kneppetelt\Users\User;

/**
 * Suggestions for fields that take email addresses. Staff only, and only
 * addresses the person may know already:
 *
 *  - accounts: staff, and guests of the groups they belong to (admins: all guests),
 *    for fields where people must have an account
 *  - emails:   recipient lists (shared by all staff), those same guests, and
 *    addresses the person sent links or upload requests to before
 *  - staff:    staff and admins, for group members
 *  - guests:   guests a guest list can take, for those who manage the list
 *
 * Emergency (break-glass) accounts are never suggested, nor are disabled ones.
 */
final class AddressBook
{
    public const LIMIT = 8;
    public const MIN_LENGTH = 2;

    public function __construct(
        private readonly Database $db,
        private readonly GuestService $guests,
    ) {
    }

    /**
     * @param string $listUuid the guest list, for $for = "guests"
     * @return list<array{email: string, name: ?string}> best matches first
     */
    public function suggest(User $user, string $for, string $query, string $listUuid = ''): array
    {
        if (!$user->isCorp() || !$user->isActive()) {
            throw new UserError('files.error.forbidden');
        }
        $query = mb_strtolower(trim($query));
        if (mb_strlen($query) < self::MIN_LENGTH || mb_strlen($query) > 100) {
            return [];
        }

        $rows = match ($for) {
            'accounts' => [...$this->staff($query, $user->id), ...$this->guestsOf($user, $query)],
            'emails' => [...$this->inLists($query), ...$this->guestsOf($user, $query), ...$this->usedBy($user, $query)],
            'staff' => $this->staff($query),
            'guests' => $this->forGuestList($user, $query, $listUuid),
            default => throw new UserError('files.error.not_found'),
        };

        $found = [];
        foreach ($rows as $row) {
            $email = mb_strtolower((string) $row['email']);
            $name = trim((string) $row['name']);
            // The same address may come from several places: keep the one with a name.
            $found[$email] ??= ['email' => $email, 'name' => null];
            $found[$email]['name'] ??= $name === '' ? null : $name;
        }
        $rank = static fn (array $r): int => str_starts_with($r['email'], $query)
            || preg_match('/(^|\s)' . preg_quote($query, '/') . '/iu', (string) $r['name']) === 1 ? 0 : 1;
        usort($found, static fn (array $a, array $b): int => [$rank($a), $a['email']] <=> [$rank($b), $b['email']]);

        return array_slice($found, 0, self::LIMIT);
    }

    /** @return list<array<string, mixed>> */
    private function staff(string $query, int $except = 0): array
    {
        return $this->search(
            "SELECT u.email, u.display_name AS name FROM users u
             WHERE u.user_type IN ('admin', 'staff') AND u.status <> 'disabled' AND u.break_glass = 0 AND u.id <> ?",
            [$except],
            'u.email',
            'u.display_name',
            $query,
        );
    }

    /** @return list<array<string, mixed>> guests of the groups $user belongs to, as on the share form */
    private function guestsOf(User $user, string $query): array
    {
        return $this->search(
            "SELECT u.email, u.display_name AS name FROM users u
             WHERE u.user_type = 'guest' AND u.status <> 'disabled'"
            . ($user->isAdmin() ? '' : ' AND u.sponsor_group_id IN (SELECT group_id FROM group_members WHERE user_id = ?)'),
            $user->isAdmin() ? [] : [$user->id],
            'u.email',
            'u.display_name',
            $query,
        );
    }

    /** @return list<array<string, mixed>> */
    private function inLists(string $query): array
    {
        return $this->search('SELECT e.email, e.name FROM recipient_list_entries e WHERE 1 = 1', [], 'e.email', 'e.name', $query);
    }

    /** @return list<array<string, mixed>> addresses $user sent links or upload requests to */
    private function usedBy(User $user, string $query): array
    {
        return [
            ...$this->search(
                'SELECT r.email, r.name FROM share_recipients r JOIN share_links l ON l.id = r.link_id WHERE l.created_by = ?',
                [$user->id],
                'r.email',
                'r.name',
                $query,
            ),
            ...$this->search(
                'SELECT r.email, r.name FROM upload_request_recipients r JOIN upload_requests q ON q.id = r.request_id WHERE q.created_by = ?',
                [$user->id],
                'r.email',
                'r.name',
                $query,
            ),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function forGuestList(User $user, string $query, string $listUuid): array
    {
        $list = $this->db->fetchOne('SELECT id, group_id FROM guest_lists WHERE uuid = ?', [$listUuid]);
        $groups = array_column($this->guests->manageableGroups($user), 'id');
        if ($list === null || !in_array((int) $list['group_id'], $groups, true)) {
            throw new UserError('files.error.forbidden');
        }

        return $this->search(
            "SELECT u.email, u.display_name AS name FROM users u
             WHERE u.user_type = 'guest' AND u.status <> 'disabled' AND u.sponsor_group_id = ?
               AND u.id NOT IN (SELECT user_id FROM guest_list_members WHERE list_id = ?)",
            [$list['group_id'], $list['id']],
            'u.email',
            'u.display_name',
            $query,
        );
    }

    /**
     * Adds the match to a query: anywhere in the address or the name, with addresses
     * and names that start with it first.
     *
     * @param list<mixed> $params
     * @param string $email the email column in $sql
     * @param string $name the name column in $sql
     * @return list<array<string, mixed>>
     */
    private function search(string $sql, array $params, string $email, string $name, string $query): array
    {
        $escaped = addcslashes($query, '\\%_');

        return $this->db->fetchAll(
            "SELECT DISTINCT s.email, s.name FROM ({$sql} AND ({$email} LIKE ? OR {$name} LIKE ?)) s
             ORDER BY (s.email LIKE ? OR s.name LIKE ? OR s.name LIKE ?) DESC, s.email LIMIT 40",
            [...$params, "%{$escaped}%", "%{$escaped}%", "{$escaped}%", "{$escaped}%", "% {$escaped}%"],
        );
    }
}
