<?php

declare(strict_types=1);

namespace Kneppetelt\Files;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\Settings;
use Kneppetelt\Core\UserError;
use Kneppetelt\Groups\GroupRepository;
use Kneppetelt\Mail\Mailer;
use Kneppetelt\Storage\StorageException;
use Kneppetelt\Storage\StorageKey;
use Kneppetelt\Storage\StorageService;
use Kneppetelt\Users\User;

/**
 * Spaces: creating and changing them (admins), group grants, quota warnings,
 * and re-reading a space's files from the storage (reindex).
 */
final class SpaceService
{
    /** @var (callable(Space): void)|null told when a space becomes sensitive */
    private $onBecameSensitive = null;

    public function __construct(
        private readonly Database $db,
        private readonly SpaceRepository $spaces,
        private readonly ItemRepository $items,
        private readonly GroupRepository $groups,
        private readonly StorageService $storages,
        private readonly AuditLog $audit,
        private readonly Settings $settings,
        private readonly Mailer $mailer,
        private readonly ?Policy $policy = null,
    ) {
    }

    /** @param callable(Space): void $listener */
    public function onBecameSensitive(callable $listener): void
    {
        $this->onBecameSensitive = $listener;
    }

    /**
     * Creates a space and its folder in the storage.
     *
     * @param array{name: string, slug: string, description: string, storage_id: int, root_path: string, kind: string,
     *              classification: string, quota_gb: string} $input
     */
    public function create(array $input, Actor $actor): Space
    {
        $values = $this->validate($input);
        $storage = $this->storages->find((int) $input['storage_id']) ?? throw new UserError('space.error.storage');
        $root = StorageKey::cleanRoot($input['root_path'] === '' ? $values['slug'] : $input['root_path'])
            ?? throw new UserError('space.error.root');

        if ($this->spaces->findBySlug($values['slug']) !== null) {
            throw new UserError('space.error.slug_taken');
        }
        foreach ($this->spaces->onStorage($storage['id']) as $other) {
            if (StorageKey::overlaps($root, $other->rootPath)) {
                throw new UserError('space.error.overlap', ['other' => $other->name]);
            }
        }

        // Plan 05: a new space is always a NEW folder.
        $driver = $this->storages->driver($storage['id']);
        try {
            if ($driver->stat($root) !== null) {
                throw new UserError('space.error.root_exists');
            }
            $driver->createFolder($root);
        } catch (StorageException $e) {
            throw new UserError('storage.error.check_failed', ['error' => $e->getMessage()]);
        }

        $space = $this->spaces->insert($values + ['storage_id' => $storage['id'], 'root_path' => $root]);
        $this->audit->record($actor, 'space.create', 'space', $space->uuid, [
            'name' => $space->name, 'slug' => $space->slug, 'storage' => $storage['name'], 'root' => $root,
            'kind' => $space->kind, 'classification' => $space->classification, 'quota_bytes' => $space->quotaBytes,
        ]);

        return $space;
    }

    /**
     * Changes name, description, classification, quota and the default file
     * expiry. Lowering the classification needs a reason (docs/design.md).
     *
     * @param array{name: string, description: string, classification: string, quota_gb: string, reason: string,
     *     expiry_days?: string} $input
     */
    public function update(Space $space, array $input, Actor $actor): Space
    {
        $values = $this->validate($input + ['slug' => $space->slug, 'kind' => $space->kind]);
        unset($values['slug'], $values['kind']);

        if ($space->isSensitive() && $values['classification'] === 'standard' && mb_strlen(trim($input['reason'])) < 5) {
            throw new UserError('files.error.reason_required');
        }

        $changes = [];
        foreach (
            ['name' => $space->name, 'description' => $space->description, 'classification' => $space->classification,
            'quota_bytes' => $space->quotaBytes] as $key => $old
        ) {
            if ($values[$key] !== $old) {
                $changes[$key] = ['from' => $old, 'to' => $values[$key]];
            }
        }
        if (array_key_exists('expiry_days', $input)) {
            // '' = the site default; 0 = never; otherwise days.
            $raw = trim($input['expiry_days']);
            if ($raw !== '' && (!ctype_digit($raw) || (int) $raw > ExpiryService::MAX_DAYS)) {
                throw new UserError('space.error.expiry');
            }
            $expiry = $raw === '' ? null : (int) $raw;
            if ($expiry !== $space->defaultExpiryDays) {
                $changes['default_expiry_days'] = ['from' => $space->defaultExpiryDays, 'to' => $expiry];
            }
        }
        if ($changes === []) {
            return $space;
        }

        $this->spaces->update($space->id, array_map(static fn (array $c): mixed => $c['to'], $changes) + ['quota_warned_percent' => null]);
        $details = ['changes' => $changes];
        if (isset($changes['classification'])) {
            $details['reason'] = mb_substr(trim($input['reason']), 0, 500);
        }
        $this->audit->record($actor, 'space.update', 'space', $space->uuid, $details);
        $updated = $this->spaces->find($space->id) ?? $space;
        if (!$space->isSensitive() && $updated->isSensitive() && $this->onBecameSensitive !== null) {
            ($this->onBecameSensitive)($updated);
        }

        return $updated;
    }

    public function setArchived(Space $space, bool $archived, Actor $actor): void
    {
        $this->spaces->update($space->id, ['archived_at' => $archived ? gmdate('Y-m-d H:i:s') : null]);
        $this->audit->record($actor, $archived ? 'space.archive' : 'space.unarchive', 'space', $space->uuid);
    }

    /** Gives a group access to a space with $role (Policy::ROLES), or changes the role it has there. */
    public function grant(Space $space, string $groupUuid, string $role, Actor $actor): void
    {
        $group = $this->groups->findByUuid($groupUuid) ?? throw new UserError('group.error.not_found');
        if (!in_array($role, Policy::ROLES, true)) {
            throw new UserError('group.error.role');
        }
        $old = $this->spaces->grantedRole($space, $group['id']);
        if ($old === $role) {
            return;
        }
        $this->spaces->grant($space, $group['id'], $role);
        $this->audit->record($actor, $old === null ? 'space.grant' : 'space.grant_role', 'space', $space->uuid, [
            'group' => $group['name'], 'from' => $old, 'to' => $role,
        ]);
    }

    public function revoke(Space $space, string $groupUuid, Actor $actor): void
    {
        $group = $this->groups->findByUuid($groupUuid) ?? throw new UserError('group.error.not_found');
        if ($this->spaces->revoke($space, $group['id'])) {
            $this->audit->record($actor, 'space.revoke', 'space', $space->uuid, ['group' => $group['name']]);
        }
    }

    /**
     * Brings the database in line with the storage, after files were changed
     * outside the app (docs/design.md). New files are added (owner unknown, scan
     * pending); missing ones go to the trash; changed sizes are re-scanned.
     *
     * Files that may still be arriving are left for a later run: temporary
     * upload names (.filepart, .part, .tmp, hidden files) and files changed in
     * the last `spaces.pickup_settle_seconds` (an upload in progress keeps
     * touching its file). They are counted as "waiting".
     *
     * @return array{added: int, removed: int, changed: int, skipped: int, waiting: int,
     *     skipped_names: list<string>, waiting_names: list<string>}
     */
    public function reindex(Space $space, Actor $actor): array
    {
        $stats = ['added' => 0, 'removed' => 0, 'changed' => 0, 'skipped' => 0, 'waiting' => 0];
        $skippedNames = [];
        $waitingNames = [];
        $settle = max(0, (int) $this->settings->get('spaces.pickup_settle_seconds', 300));
        $now = time();
        $driver = $this->storages->driver($space->storageId);

        // Live items by storage key.
        $known = [];
        foreach ($this->db->fetchAll('SELECT * FROM items WHERE space_id = ? AND deleted_at IS NULL', [$space->id]) as $row) {
            $known[(string) $row['storage_key']] = Item::fromRow($row);
        }

        $seen = [];
        $entries = iterator_to_array($driver->listTree($space->rootPath), false);
        // Parents before children.
        usort(
            $entries,
            static fn (array $a, array $b): int => substr_count($a['key'], '/') <=> substr_count($b['key'], '/') ?: strcmp($a['key'], $b['key']),
        );

        foreach ($entries as $entry) {
            $key = $entry['key'];
            if (str_contains($key, '/.kneppetelt')) {
                continue; // trash, quarantine, temp files
            }
            $name = basename($key);
            $parentKey = StorageKey::parent($key);
            $parent = $parentKey === $space->rootPath ? null : ($known[$parentKey] ?? null);
            $relative = ltrim(substr($key, strlen($space->rootPath)), '/');
            $recent = isset($entry['modified']) && $now - $entry['modified'] < $settle;
            if (!$entry['isFolder'] && (self::isTemporaryName($name) || $recent)) {
                // Still arriving: keep what is known, add nothing yet.
                $seen[$key] = true;
                $stats['waiting']++;
                $waitingNames[] = $relative;
                continue;
            }
            if (StorageKey::cleanName($name) !== $name || ($parentKey !== $space->rootPath && $parent === null)) {
                $stats['skipped']++; // Unsupported name, or inside a skipped folder.
                $skippedNames[] = $relative;
                continue;
            }
            $seen[$key] = true;

            $item = $known[$key] ?? null;
            if ($item === null) {
                $known[$key] = $this->items->insert([
                    'space_id' => $space->id,
                    'parent_id' => $parent?->id,
                    'name' => $name,
                    'is_folder' => $entry['isFolder'],
                    'storage_key' => $key,
                    'size' => $entry['size'],
                    'mime_type' => $entry['isFolder'] ? null : 'application/octet-stream',
                    'scan_status' => $entry['isFolder'] ? null : 'pending',
                    'expires_at' => $entry['isFolder'] ? null : Expiry::forNewFile($space, $this->settings),
                ]);
                $stats['added']++;
            } elseif (!$item->isFolder && $item->size !== $entry['size']) {
                $this->items->update($item->id, ['size' => $entry['size'], 'sha256' => null, 'scan_status' => 'pending', 'scan_detail' => null]);
                $stats['changed']++;
            }
        }

        $now = gmdate('Y-m-d H:i:s');
        $realFolders = $driver instanceof \Kneppetelt\Storage\Drivers\LocalStorage;
        foreach ($known as $key => $item) {
            if (isset($seen[$key])) {
                continue;
            }
            if ($item->isFolder) {
                // Keep a folder that still holds files, and an empty folder on a
                // storage without real folders (Azure), where it exists only here.
                if ($this->hasLiveChildIn($item, $seen) || (!$realFolders && $this->isEmptyFolder($item))) {
                    continue;
                }
            }
            $this->items->update($item->id, ['deleted_at' => $now]);
            $stats['removed']++;
        }

        $this->audit->record($actor, 'space.reindex', 'space', $space->uuid, $stats);

        return $stats + ['skipped_names' => array_slice($skippedNames, 0, 50), 'waiting_names' => array_slice($waitingNames, 0, 50)];
    }

    /**
     * "Pick up new files" in the file browser: a reindex that a space's managers
     * may run, in spaces whose folder also receives files from outside (SFTP).
     *
     * @return array{added: int, removed: int, changed: int, skipped: int, waiting: int,
     *     skipped_names: list<string>, waiting_names: list<string>}
     */
    public function pickUp(User $user, Space $space, Actor $actor): array
    {
        $allowed = $this->policy !== null && $this->policy->can($user, Policy::PICK_UP, $space, null);
        if (!$space->externalUploads || $space->archivedAt !== null || !$allowed) {
            throw new UserError('files.error.forbidden');
        }

        return $this->reindex($space, $actor);
    }

    /**
     * Gives every live file in $space a new expiry: $days from now, or never (0).
     * For admins, e.g. to keep an archive space's existing files after the upgrade
     * that introduced expiry. Returns how many files changed.
     */
    public function applyExpiryToExisting(Space $space, int $days, Actor $actor): int
    {
        $expires = $days === 0 ? null : gmdate('Y-m-d H:i:s', time() + min($days, ExpiryService::MAX_DAYS) * 86400);
        $count = $this->db->execute(
            'UPDATE items SET expires_at = ?, expiry_warned_at = NULL WHERE space_id = ? AND is_folder = 0 AND deleted_at IS NULL',
            [$expires, $space->id],
        );
        $this->audit->record($actor, 'space.expiry_applied', 'space', $space->uuid, ['days' => $days, 'files' => $count]);

        return $count;
    }

    /** Admins mark a space whose folder also receives files from outside, such as over SFTP. */
    public function setExternalUploads(Space $space, bool $on, Actor $actor): void
    {
        if ($space->externalUploads === $on) {
            return;
        }
        $this->spaces->update($space->id, ['external_uploads' => $on ? 1 : 0]);
        $this->audit->record($actor, 'space.external_uploads', 'space', $space->uuid, ['on' => $on]);
    }

    /** Names that upload tools give a file while it is still being written. */
    public static function isTemporaryName(string $name): bool
    {
        return str_starts_with($name, '.') || str_starts_with($name, '~$')
            || preg_match('/\.(filepart|part|partial|tmp|temp|crdownload|upload)$/i', $name) === 1;
    }

    /**
     * Emails managers and admins when a space passes 80% / 95% of its quota.
     * Run by cron hourly. Returns the number of warnings sent.
     */
    public function quotaWarnings(): int
    {
        $levels = array_map('intval', (array) $this->settings->get('spaces.quota_warning_percents', [80, 95]));
        sort($levels);
        $sent = 0;

        foreach ($this->spaces->all() as $space) {
            if ($space->quotaBytes === null || $space->quotaBytes === 0) {
                continue;
            }
            $used = $this->spaces->usedBytes($space);
            $percent = (int) floor($used * 100 / $space->quotaBytes);
            $reached = null;
            foreach ($levels as $level) {
                if ($percent >= $level) {
                    $reached = $level;
                }
            }

            if ($reached === null) {
                if ($space->quotaWarnedPercent !== null) {
                    $this->spaces->update($space->id, ['quota_warned_percent' => null]);
                }
                continue;
            }
            if ($space->quotaWarnedPercent !== null && $space->quotaWarnedPercent >= $reached) {
                continue;
            }

            $recipients = $this->spaces->managers($space);
            foreach ($this->db->fetchAll("SELECT email, display_name FROM users WHERE user_type = 'admin' AND status = 'active'") as $admin) {
                $recipients[] = [
                    'email' => (string) $admin['email'],
                    'name' => $admin['display_name'] === null ? null : (string) $admin['display_name'],
                ];
            }
            $emails = [];
            foreach ($recipients as $recipient) {
                if (isset($emails[$recipient['email']])) {
                    continue;
                }
                $emails[$recipient['email']] = true;
                $this->mailer->queue($recipient['email'], $recipient['name'], 'quota_warning', [
                    'spaceName' => $space->name,
                    'percent' => $percent,
                    'used' => UploadService::formatBytes($used),
                    'quota' => UploadService::formatBytes($space->quotaBytes),
                ]);
                $sent++;
            }
            $this->spaces->update($space->id, ['quota_warned_percent' => $reached]);
        }

        return $sent;
    }

    /**
     * @param array<string, string|int> $input
     * @return array{name: string, slug: string, description: ?string, kind: string, classification: string, quota_bytes: ?int}
     */
    private function validate(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            throw new UserError('space.error.name');
        }
        $slug = strtolower(trim((string) ($input['slug'] ?? '')));
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $slug) !== 1) {
            throw new UserError('space.error.slug');
        }
        $kind = (string) ($input['kind'] ?? 'share');
        $classification = (string) ($input['classification'] ?? 'standard');
        if (!in_array($kind, ['share', 'inbox'], true) || !in_array($classification, ['standard', 'sensitive'], true)) {
            throw new UserError('space.error.kind');
        }

        $quota = trim((string) ($input['quota_gb'] ?? ''));
        if ($quota === '') {
            $quotaBytes = null; // unlimited
        } elseif (is_numeric($quota) && (float) $quota > 0 && (float) $quota <= 1024 * 1024) {
            $quotaBytes = (int) round((float) $quota * 1024 ** 3);
        } else {
            throw new UserError('space.error.quota');
        }

        $description = trim((string) ($input['description'] ?? ''));

        return [
            'name' => $name,
            'slug' => $slug,
            'description' => $description === '' ? null : mb_substr($description, 0, 500),
            'kind' => $kind,
            'classification' => $classification,
            'quota_bytes' => $quotaBytes,
        ];
    }

    /** @param array<string, true> $seen */
    private function hasLiveChildIn(Item $folder, array $seen): bool
    {
        foreach ($this->items->descendants($folder) as $child) {
            if (isset($seen[$child->storageKey])) {
                return true;
            }
        }

        return false;
    }

    private function isEmptyFolder(Item $folder): bool
    {
        foreach ($this->items->descendants($folder) as $child) {
            if (!$child->isDeleted()) {
                return false;
            }
        }

        return true;
    }
}
