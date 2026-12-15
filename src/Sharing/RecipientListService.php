<?php

declare(strict_types=1);

namespace Kneppetelt\Sharing;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\UserError;
use Kneppetelt\Users\User;

/**
 * Recipient lists: named sets of email addresses without accounts, for
 * mass distribution with personal links (decision 10). Any staff member may
 * use any list; its creator and admins may change it.
 */
final class RecipientListService
{
    public const MAX_ENTRIES = 5000;

    public function __construct(
        private readonly Database $db,
        private readonly AuditLog $audit,
    ) {
    }

    /** @return list<array{uuid: string, name: string, entries: int, created_by: ?int, creator: ?string}> */
    public function all(): array
    {
        return array_map(static fn (array $r): array => [
            'uuid' => (string) $r['uuid'], 'name' => (string) $r['name'], 'entries' => (int) $r['entries'],
            'created_by' => $r['created_by'] === null ? null : (int) $r['created_by'],
            'creator' => $r['creator'] === null ? null : (string) $r['creator'],
        ], $this->db->fetchAll(
            'SELECT l.uuid, l.name, l.created_by, COALESCE(u.display_name, u.email) AS creator,
                    (SELECT COUNT(*) FROM recipient_list_entries e WHERE e.list_id = l.id) AS entries
             FROM recipient_lists l LEFT JOIN users u ON u.id = l.created_by ORDER BY l.name',
        ));
    }

    /** @return array<string, mixed>|null */
    public function find(string $uuid): ?array
    {
        return $this->db->fetchOne(
            'SELECT l.*, COALESCE(u.display_name, u.email) AS creator FROM recipient_lists l LEFT JOIN users u ON u.id = l.created_by
             WHERE l.uuid = ?',
            [$uuid],
        );
    }

    /**
     * @return list<array{email: string, name: ?string}>
     *
     * @param array<string, mixed> $list
     */
    public function entries(array $list): array
    {
        $rows = $this->db->fetchAll('SELECT email, name FROM recipient_list_entries WHERE list_id = ? ORDER BY email', [$list['id']]);

        return array_map(static fn (array $r): array => [
            'email' => (string) $r['email'],
            'name' => $r['name'] === null ? null : (string) $r['name'],
        ], $rows);
    }

    /** @param array<string, mixed> $list */
    public function canEdit(User $user, array $list): bool
    {
        return $user->isAdmin() || (int) $list['created_by'] === $user->id;
    }

    public function create(User $by, string $name, Actor $actor): string
    {
        if (!$by->isCorp()) {
            throw new UserError('files.error.forbidden');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new UserError('list.error.name');
        }
        if ($this->db->fetchValue('SELECT 1 FROM recipient_lists WHERE name = ?', [$name]) !== null) {
            throw new UserError('list.error.exists');
        }
        $uuid = Crypto::uuid();
        $this->db->execute(
            'INSERT INTO recipient_lists (uuid, name, created_by, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [$uuid, $name, $by->id],
        );
        $this->audit->record($actor, 'recipient_list.create', 'recipient_list', $uuid, ['name' => $name]);

        return $uuid;
    }

    /**
     * Adds addresses from pasted text or a CSV file: one address per line, or
     * CSV rows "email,name" (a header row is skipped). Returns how many were added.
         * @param array<string, mixed> $list
     */
    public function import(User $by, array $list, string $text, Actor $actor): int
    {
        $this->assertEdit($by, $list);
        $added = 0;
        $current = (int) $this->db->fetchValue('SELECT COUNT(*) FROM recipient_list_entries WHERE list_id = ?', [$list['id']]);
        foreach (self::parse($text) as $entry) {
            if ($current + $added >= self::MAX_ENTRIES) {
                throw new UserError('list.error.too_many', ['max' => self::MAX_ENTRIES]);
            }
            $added += $this->db->execute(
                'INSERT IGNORE INTO recipient_list_entries (list_id, email, name) VALUES (?, ?, ?)',
                [$list['id'], $entry['email'], $entry['name']],
            );
        }
        $this->audit->record($actor, 'recipient_list.import', 'recipient_list', (string) $list['uuid'], ['added' => $added]);

        return $added;
    }

    /** @param array<string, mixed> $list */
    public function removeEntry(User $by, array $list, string $email, Actor $actor): void
    {
        $this->assertEdit($by, $list);
        $this->db->execute('DELETE FROM recipient_list_entries WHERE list_id = ? AND email = ?', [$list['id'], mb_strtolower($email)]);
        $this->audit->record($actor, 'recipient_list.remove', 'recipient_list', (string) $list['uuid'], ['email' => $email]);
    }

    /** @param array<string, mixed> $list */
    public function delete(User $by, array $list, Actor $actor): void
    {
        $this->assertEdit($by, $list);
        $this->db->execute('DELETE FROM recipient_lists WHERE id = ?', [$list['id']]);
        $this->audit->record($actor, 'recipient_list.delete', 'recipient_list', (string) $list['uuid'], ['name' => $list['name']]);
    }

    /**
     * Parses addresses from text or CSV. Invalid lines are refused with the line number.
     *
     * @return list<array{email: string, name: ?string}>
     */
    public static function parse(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text; // UTF-8 BOM from spreadsheets
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $n => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $fields = str_getcsv(str_replace(';', ',', $line), ',', '"', '');
            $email = mb_strtolower(trim((string) ($fields[0] ?? '')));
            $name = trim((string) ($fields[1] ?? ''));
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                if ($n === 0 && str_contains($email, 'mail')) {
                    continue; // header row
                }
                throw new UserError('list.error.line', ['line' => $n + 1]);
            }
            $out[$email] = ['email' => $email, 'name' => $name === '' ? null : mb_substr($name, 0, 200)];
        }

        return array_values($out);
    }

    /** @param array<string, mixed> $list */
    private function assertEdit(User $by, array $list): void
    {
        if (!$this->canEdit($by, $list)) {
            throw new UserError('files.error.forbidden');
        }
    }
}
