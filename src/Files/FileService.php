<?php

declare(strict_types=1);

namespace Kneppetelt\Files;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\Settings;
use Kneppetelt\Core\UserError;
use Kneppetelt\Storage\StorageException;
use Kneppetelt\Storage\StorageKey;
use Kneppetelt\Storage\StorageService;
use Kneppetelt\Users\User;

/**
 * File and folder operations with their rules: permissions ({@see Policy}),
 * classification, quotas, names, the trash, and the audit log.
 *
 * The database is the index; storage keys mirror the folder tree, so the
 * storage stays browsable with ordinary tools. Deleted items move to
 * `<space root>/.kneppetelt-trash/<uuid>` until purged.
 */
final class FileService
{
    public const TRASH = '.kneppetelt-trash';

    /** @var (callable(list<int>, string): void)|null told when files leave ("deleted") or become "sensitive" */
    private $onItemsChanged = null;

    public function __construct(
        private readonly ItemRepository $items,
        private readonly SpaceRepository $spaces,
        private readonly StorageService $storages,
        private readonly Policy $policy,
        private readonly AuditLog $audit,
        private readonly Settings $settings,
        private readonly string $tmpDir,
    ) {
    }

    /** @param callable(list<int>, string): void $listener */
    public function onItemsChanged(callable $listener): void
    {
        $this->onItemsChanged = $listener;
    }

    /** @param list<int> $ids */
    private function changed(array $ids, string $reason): void
    {
        if ($this->onItemsChanged !== null && $ids !== []) {
            ($this->onItemsChanged)($ids, $reason);
        }
    }

    /** @return list<int> the item and, for a folder, everything below it */
    private function treeIds(Item $item): array
    {
        return [$item->id, ...array_map(static fn (Item $i): int => $i->id, $item->isFolder ? $this->items->descendants($item) : [])];
    }

    public function policy(): Policy
    {
        return $this->policy;
    }

    /**
     * The folder or file at $path ("a/b/c.pdf") in $space, null for the root.
     * Throws UserError 'files.error.not_found' if it does not exist or $user may not see it.
     */
    public function resolve(User $user, Space $space, string $path): ?Item
    {
        $names = array_values(array_filter(explode('/', trim($path, '/')), static fn (string $n): bool => $n !== ''));
        try {
            $item = $this->items->byPath($space->id, $names);
        } catch (\OutOfBoundsException) {
            throw new UserError('files.error.not_found');
        }
        if (!$this->policy->can($user, Policy::VIEW, $space, $item)) {
            throw new UserError('files.error.not_found');
        }
        // An owned_only user must also own every folder on the way.
        if ($item !== null && !$this->policy->seesAll($user, $space)) {
            foreach ($this->items->ancestors($item) as $folder) {
                if ($folder->uploadedBy !== $user->id) {
                    throw new UserError('files.error.not_found');
                }
            }
        }

        return $item;
    }

    /** @return list<Item> what $user may see in a folder (or the root) */
    public function listFolder(User $user, Space $space, ?Item $folder): array
    {
        if (!$this->policy->can($user, Policy::LIST, $space, $folder)) {
            throw new UserError('files.error.not_found');
        }

        return $this->items->children($space->id, $folder?->id, $this->policy->seesAll($user, $space) ? null : $user->id);
    }

    /** Path of names from the space root to $item, e.g. "reports/2026". */
    public function pathOf(Item $item): string
    {
        $names = array_map(static fn (Item $i): string => $i->name, $this->items->ancestors($item));
        $names[] = $item->name;

        return implode('/', $names);
    }

    /** True if $item counts as sensitive: its space, itself, or a folder above it is. */
    public function isSensitive(Item $item, ?Space $space = null): bool
    {
        $space ??= $this->spaces->find($item->spaceId);
        if ($space?->isSensitive() || $item->classification === 'sensitive') {
            return true;
        }
        foreach ($this->items->ancestors($item) as $folder) {
            if ($folder->classification === 'sensitive') {
                return true;
            }
        }

        return false;
    }

    /** True if something placed in $folder (or the root of $space) would be sensitive. */
    public function isSensitiveTarget(Space $space, ?Item $folder): bool
    {
        return $space->isSensitive() || ($folder !== null && $this->isSensitive($folder, $space));
    }

    public function createFolder(User $user, Space $space, ?Item $parent, string $name, Actor $actor): Item
    {
        $this->assertFolderTarget($user, $space, $parent);
        $name = $this->cleanName($name);
        if ($this->items->childByName($space->id, $parent?->id, $name) !== null) {
            throw new UserError('files.error.name_taken', ['name' => $name]);
        }

        $key = $this->keyFor($space, $parent, $name);
        $this->storage($space)->createFolder($key);
        $folder = $this->items->insert([
            'space_id' => $space->id,
            'parent_id' => $parent?->id,
            'name' => $name,
            'is_folder' => true,
            'storage_key' => $key,
            'uploaded_by_user_id' => $user->id,
        ]);
        $this->audit->record($actor, 'item.create_folder', 'item', $folder->uuid, ['space' => $space->slug, 'path' => $this->pathOf($folder)]);

        return $folder;
    }

    /**
     * Stores a finished upload: picks a free name ("report (2).pdf" if taken),
     * writes the file to the storage and records it. $tmpPath is consumed.
     *
     * @param array{status: string, detail: ?string} $scan
     */
    public function storeUpload(
        User $user,
        Space $space,
        ?Item $parent,
        string $name,
        string $tmpPath,
        int $size,
        string $sha256,
        string $mimeType,
        array $scan,
        Actor $actor,
    ): Item {
        $this->assertFolderTarget($user, $space, $parent);
        $this->assertQuota($space, $size);

        $name = $this->freeName($space, $parent, $this->cleanName($name));
        $key = $this->keyFor($space, $parent, $name);
        $this->storage($space)->putFile($key, $tmpPath);

        try {
            $item = $this->items->insert([
                'space_id' => $space->id,
                'parent_id' => $parent?->id,
                'name' => $name,
                'storage_key' => $key,
                'size' => $size,
                'mime_type' => $mimeType,
                'sha256' => $sha256,
                'uploaded_by_user_id' => $user->id,
                'scan_status' => $scan['status'],
                'scan_detail' => $scan['detail'],
                'expires_at' => Expiry::forNewFile($space, $this->settings),
            ]);
        } catch (\PDOException $e) {
            // Lost a race for the name: do not leave an orphan file behind.
            $this->storage($space)->delete($key);
            throw new UserError('files.error.name_taken', ['name' => $name]);
        }

        $this->audit->record($actor, 'item.upload', 'item', $item->uuid, [
            'space' => $space->slug, 'path' => $this->pathOf($item), 'size' => $size, 'sha256' => $sha256, 'scan' => $scan['status'],
        ]);

        return $item;
    }

    /**
     * Stores a file received through an upload request (the caller has checked
     * the request: who may upload, limits, scan). No role check here: the
     * request is the permission. $tmpPath is consumed.
     *
     * @param array{status: string, detail: ?string} $scan
     * @param array{uploader: ?int, requester: int, request: int, recipient: ?int} $from
     */
    public function storeReceived(
        Space $space,
        Item $folder,
        string $name,
        string $tmpPath,
        int $size,
        string $sha256,
        string $mimeType,
        array $scan,
        array $from,
        Actor $actor,
    ): Item {
        if (!$folder->isFolder || $folder->isDeleted() || $folder->spaceId !== $space->id) {
            throw new UserError('files.error.not_found');
        }
        $this->assertQuota($space, $size);

        $name = $this->freeName($space, $folder, $this->cleanName($name));
        $key = $this->keyFor($space, $folder, $name);
        $this->storage($space)->putFile($key, $tmpPath);
        try {
            $item = $this->items->insert([
                'space_id' => $space->id, 'parent_id' => $folder->id, 'name' => $name, 'storage_key' => $key,
                'size' => $size, 'mime_type' => $mimeType, 'sha256' => $sha256,
                'uploaded_by_user_id' => $from['uploader'], 'received_for_user_id' => $from['requester'],
                'received_via_request_id' => $from['request'], 'received_from_recipient_id' => $from['recipient'],
                'scan_status' => $scan['status'], 'scan_detail' => $scan['detail'],
                'expires_at' => Expiry::forNewFile($space, $this->settings),
            ]);
        } catch (\PDOException) {
            $this->storage($space)->delete($key);
            throw new UserError('files.error.name_taken', ['name' => $name]);
        }

        $this->audit->record($actor, 'item.receive', 'item', $item->uuid, [
            'space' => $space->slug, 'path' => $this->pathOf($item), 'size' => $size, 'sha256' => $sha256, 'scan' => $scan['status'],
        ]);

        return $item;
    }

    public function rename(User $user, Item $item, string $newName, Actor $actor): Item
    {
        $space = $this->spaceOf($item);
        $this->assertCan($user, Policy::MODIFY, $space, $item);
        $newName = $this->cleanName($newName);
        if ($newName === $item->name) {
            return $item;
        }
        $existing = $this->items->childByName($space->id, $item->parentId, $newName);
        // Allow changing only the letter case of a name.
        if ($existing !== null && $existing->id !== $item->id) {
            throw new UserError('files.error.name_taken', ['name' => $newName]);
        }

        $parent = $item->parentId === null ? null : $this->items->find($item->parentId);
        $oldPath = $this->pathOf($item);
        $newKey = $this->keyFor($space, $parent, $newName);
        $this->relocate($item, $space, $space, $newKey, $parent, $newName);
        $this->audit->record($actor, 'item.rename', 'item', $item->uuid, ['space' => $space->slug, 'from' => $oldPath, 'to' => $newName]);

        return $this->items->find($item->id) ?? $item;
    }

    public function move(User $user, Item $item, Space $target, ?Item $folder, Actor $actor): Item
    {
        $space = $this->spaceOf($item);
        $this->assertCan($user, Policy::MODIFY, $space, $item);
        $this->assertFolderTarget($user, $target, $folder);
        $this->assertNotIntoItself($item, $folder);
        $this->assertClassificationAllows($item, $space, $target, $folder);
        if ($target->id !== $space->id) {
            $this->assertQuota($target, $this->treeSize($item));
        }
        if ($this->items->childByName($target->id, $folder?->id, $item->name) !== null) {
            throw new UserError('files.error.name_taken', ['name' => $item->name]);
        }

        $from = $space->slug . ':/' . $this->pathOf($item);
        $this->relocate($item, $space, $target, $this->keyFor($target, $folder, $item->name), $folder, $item->name);
        $moved = $this->items->find($item->id) ?? $item;
        if ($this->isSensitive($moved, $target)) {
            $this->changed($this->treeIds($moved), 'sensitive');
        }
        $this->audit->record($actor, 'item.move', 'item', $item->uuid, ['from' => $from, 'to' => $target->slug . ':/' . $this->pathOf($moved)]);

        return $moved;
    }

    public function copy(User $user, Item $item, Space $target, ?Item $folder, Actor $actor): Item
    {
        $space = $this->spaceOf($item);
        $this->assertCan($user, Policy::VIEW, $space, $item);
        $this->assertFolderTarget($user, $target, $folder);
        $this->assertNotIntoItself($item, $folder);
        $this->assertClassificationAllows($item, $space, $target, $folder);
        $this->assertQuota($target, $this->treeSize($item));
        if (!$item->isReleased()) {
            throw new UserError('files.error.not_scanned');
        }

        $copy = $this->copyTree($user, $item, $space, $target, $folder, $this->freeName($target, $folder, $item->name));
        $this->audit->record($actor, 'item.copy', 'item', $copy->uuid, [
            'source' => $item->uuid, 'from' => $space->slug . ':/' . $this->pathOf($item), 'to' => $target->slug . ':/' . $this->pathOf($copy),
        ]);

        return $copy;
    }

    /** Moves an item (and a folder's contents) to the trash. */
    public function delete(User $user, Item $item, Actor $actor): void
    {
        $this->assertCan($user, Policy::MODIFY, $this->spaceOf($item), $item);
        $this->moveToTrash($item, $user->id, $actor, 'item.delete');
    }

    /** Moves an expired file to the trash. Run by cron through ExpiryService. */
    public function trashExpired(Item $item, Actor $actor): void
    {
        $this->moveToTrash($item, null, $actor, 'item.expire');
    }

    /** Moves an empty inbox folder to the trash. Run by cron through InboxCleanup. */
    public function trashEmptyFolder(Item $folder, Actor $actor): void
    {
        $this->moveToTrash($folder, null, $actor, 'item.empty_folder');
    }

    private function moveToTrash(Item $item, ?int $byUserId, Actor $actor, string $action): void
    {
        $space = $this->spaceOf($item);
        $path = $this->pathOf($item);
        $now = gmdate('Y-m-d H:i:s');
        $trashKey = StorageKey::join($space->rootPath, self::TRASH, $item->uuid);
        $driver = $this->storage($space);
        if ($driver->stat($item->storageKey) !== null) {
            $driver->move($item->storageKey, $trashKey);
        }

        $descendants = $item->isFolder ? $this->items->descendants($item) : [];
        $this->items->rekeyDescendants($item, $item->storageKey, $trashKey, $space->id);
        foreach ($descendants as $child) {
            if ($child->deletedAt === null) {
                $this->items->update($child->id, ['deleted_at' => $now, 'deleted_by_user_id' => $byUserId]);
            }
        }
        $this->items->update($item->id, ['deleted_at' => $now, 'deleted_by_user_id' => $byUserId, 'storage_key' => $trashKey]);
        $this->audit->record($actor, $action, 'item', $item->uuid, ['space' => $space->slug, 'path' => $path]);
        $this->changed(array_merge([$item->id], array_map(static fn (Item $i): int => $i->id, $descendants)), 'deleted');
    }

    /** Brings an item back from the trash to where it was. */
    public function restore(User $user, Item $item, Actor $actor): Item
    {
        $space = $this->spaceOf($item);
        $this->assertCan($user, Policy::TRASH, $space, $item);
        if (!$item->isDeleted() || $item->scanStatus === 'infected') {
            throw new UserError('files.error.not_found');
        }
        $parent = $item->parentId === null ? null : $this->items->find($item->parentId);
        if ($parent !== null && $parent->isDeleted()) {
            throw new UserError('files.error.restore_parent_deleted');
        }
        if ($this->items->childByName($space->id, $parent?->id, $item->name) !== null) {
            throw new UserError('files.error.name_taken', ['name' => $item->name]);
        }

        $key = $this->keyFor($space, $parent, $item->name);
        $driver = $this->storage($space);
        if ($driver->stat($item->storageKey) !== null) {
            $driver->move($item->storageKey, $key);
        }
        $deletedAt = $item->deletedAt;
        $this->items->rekeyDescendants($item, $item->storageKey, $key, $space->id);
        foreach ($item->isFolder ? $this->items->descendants($item) : [] as $child) {
            if ($child->deletedAt === $deletedAt) {
                $this->items->update($child->id, ['deleted_at' => null, 'deleted_by_user_id' => null]);
            }
        }
        $this->items->update($item->id, ['deleted_at' => null, 'deleted_by_user_id' => null, 'storage_key' => $key]);
        if (!$item->isFolder && $item->expiresAt !== null && strtotime($item->expiresAt . ' UTC') <= time()) {
            // Restored after it expired: a fresh period, or the next cron run would trash it again.
            $this->items->update($item->id, ['expires_at' => Expiry::forNewFile($space, $this->settings), 'expiry_warned_at' => null]);
        }
        $restored = $this->items->find($item->id) ?? $item;
        $this->audit->record($actor, 'item.restore', 'item', $item->uuid, ['space' => $space->slug, 'path' => $this->pathOf($restored)]);

        return $restored;
    }

    /** @return list<Item> the trash as $user may see it */
    public function trash(User $user, Space $space): array
    {
        $this->assertCan($user, Policy::TRASH, $space, null);

        return $this->items->trash($space->id, $this->policy->seesAll($user, $space) ? null : $user->id);
    }

    /** Deletes trash older than the retention for good. Run by cron. Returns items purged. */
    public function purgeTrash(): int
    {
        $days = max(1, (int) $this->settings->get('items.trash_days', 30));
        $purged = 0;
        $done = [];
        foreach ($this->items->expiredTrash($days) as $item) {
            if (isset($done[$item->id])) {
                continue; // Went with its folder.
            }
            $space = $this->spaces->find($item->spaceId);
            if ($space === null) {
                continue;
            }
            $descendants = $item->isFolder ? $this->items->descendants($item) : [];
            try {
                $driver = $this->storage($space);
                $item->isFolder ? $driver->deleteFolder($item->storageKey) : $driver->delete($item->storageKey);
                foreach ($descendants as $child) {
                    // Deleted before its folder was: it has its own place in the trash.
                    if (!str_starts_with($child->storageKey, $item->storageKey . '/')) {
                        $child->isFolder ? $driver->deleteFolder($child->storageKey) : $driver->delete($child->storageKey);
                    }
                }
            } catch (StorageException) {
                continue; // Try again next run.
            }
            foreach ($descendants as $child) {
                $this->items->deleteRow($child->id);
                $done[$child->id] = true;
                $purged++;
            }
            $this->items->deleteRow($item->id);
            $purged++;
        }

        return $purged;
    }

    /** Marks an item sensitive ($sensitive true), or removes its own marking (managers, with a reason). */
    public function setClassification(User $user, Item $item, bool $sensitive, string $reason, Actor $actor): void
    {
        $space = $this->spaceOf($item);
        if ($sensitive) {
            $this->assertCan($user, Policy::RAISE, $space, $item);
            if ($item->classification === 'sensitive') {
                return;
            }
            $this->items->update($item->id, ['classification' => 'sensitive']);
            $this->audit->record($actor, 'item.classification_raise', 'item', $item->uuid, ['space' => $space->slug, 'path' => $this->pathOf($item)]);
            $this->changed($this->treeIds($item), 'sensitive');

            return;
        }

        $this->assertCan($user, Policy::LOWER, $space, $item);
        if ($item->classification !== 'sensitive') {
            return;
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new UserError('files.error.reason_required');
        }
        $this->items->update($item->id, ['classification' => null]);
        $this->audit->record($actor, 'item.classification_lower', 'item', $item->uuid, [
            'space' => $space->slug, 'path' => $this->pathOf($item), 'reason' => mb_substr($reason, 0, 500),
        ]);
    }

    /**
     * Writes a file's bytes (or a range) to $out. The caller checks permissions and scan status.
     *
     * @param resource $out
     */
    public function readTo(Item $item, $out, int $offset = 0, ?int $length = null): void
    {
        $this->storage($this->spaceOf($item))->readTo($item->storageKey, $out, $offset, $length);
    }

    public function spaceOf(Item $item): Space
    {
        return $this->spaces->find($item->spaceId) ?? throw new UserError('files.error.not_found');
    }

    // --- Rules ------------------------------------------------------------------

    private function assertCan(User $user, string $action, Space $space, ?Item $item): void
    {
        if (!$this->policy->can($user, $action, $space, $item)) {
            throw new UserError('files.error.forbidden');
        }
    }

    /** $user may put things into $folder (or the root of $space). */
    public function assertFolderTarget(User $user, Space $space, ?Item $folder): void
    {
        if ($space->archivedAt !== null) {
            throw new UserError('files.error.archived');
        }
        if ($folder !== null && (!$folder->isFolder || $folder->isDeleted() || $folder->spaceId !== $space->id)) {
            throw new UserError('files.error.not_found');
        }
        $this->assertCan($user, Policy::UPLOAD, $space, $folder);
    }

    private function assertNotIntoItself(Item $item, ?Item $folder): void
    {
        if ($folder === null || !$item->isFolder) {
            return;
        }
        if ($folder->id === $item->id) {
            throw new UserError('files.error.into_itself');
        }
        foreach ($this->items->ancestors($folder) as $ancestor) {
            if ($ancestor->id === $item->id) {
                throw new UserError('files.error.into_itself');
            }
        }
    }

    /** Sensitive content may never go where it would count as standard (docs/design.md, "Classification"). */
    private function assertClassificationAllows(Item $item, Space $from, Space $to, ?Item $folder): void
    {
        if ($this->isSensitive($item, $from) && !$this->isSensitiveTarget($to, $folder)) {
            throw new UserError('files.error.sensitive_to_standard');
        }
    }

    public function assertQuota(Space $space, int $addBytes): void
    {
        if ($space->quotaBytes !== null && $this->spaces->usedBytes($space) + $addBytes > $space->quotaBytes) {
            throw new UserError('files.error.quota');
        }
    }

    private function cleanName(string $name): string
    {
        $clean = StorageKey::cleanName($name);
        if ($clean === null || str_starts_with($clean, '.kneppetelt')) {
            throw new UserError('files.error.name_invalid');
        }

        return $clean;
    }

    /** $name, or "$name (2)", "(3)"... if taken. */
    private function freeName(Space $space, ?Item $parent, string $name): string
    {
        if ($this->items->childByName($space->id, $parent?->id, $name) === null) {
            return $name;
        }
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $base = $ext === '' ? $name : substr($name, 0, -strlen($ext) - 1);
        for ($n = 2; $n < 1000; $n++) {
            $candidate = StorageKey::cleanName("{$base} ({$n})" . ($ext === '' ? '' : ".{$ext}")) ?? $name;
            if ($this->items->childByName($space->id, $parent?->id, $candidate) === null) {
                return $candidate;
            }
        }

        throw new UserError('files.error.name_taken', ['name' => $name]);
    }

    private function keyFor(Space $space, ?Item $parent, string $name): string
    {
        return StorageKey::join($parent === null ? $space->rootPath : $parent->storageKey, $name);
    }

    private function storage(Space $space): \Kneppetelt\Storage\StorageDriver
    {
        return $this->storages->driver($space->storageId);
    }

    /** Total bytes of a file, or of all files in a folder. */
    private function treeSize(Item $item): int
    {
        if (!$item->isFolder) {
            return $item->size;
        }
        $total = 0;
        foreach ($this->items->descendants($item) as $child) {
            if (!$child->isFolder && !$child->isDeleted()) {
                $total += $child->size;
            }
        }

        return $total;
    }

    /** Moves an item's bytes to $newKey and updates it (and a folder's contents) in the database. */
    private function relocate(Item $item, Space $from, Space $to, string $newKey, ?Item $parent, string $name): void
    {
        if ($from->storageId === $to->storageId) {
            $driver = $this->storage($from);
            if ($driver->stat($item->storageKey) !== null) {
                $driver->move($item->storageKey, $newKey);
            } elseif ($item->isFolder) {
                $driver->createFolder($newKey);
            }
        } else {
            $this->transferTree($item, $from, $to, $newKey);
        }

        if ($from->id !== $to->id && $item->isFolder) {
            // Trashed items stay in the old space's trash and would restore to its root.
            foreach ($this->items->descendants($item) as $child) {
                $parentOfChild = $child->parentId === null ? null : $this->items->find($child->parentId);
                if ($child->isDeleted() && ($parentOfChild === null || !$parentOfChild->isDeleted())) {
                    $this->items->update($child->id, ['parent_id' => null]);
                }
            }
        }
        $this->items->rekeyDescendants($item, $item->storageKey, $newKey, $to->id);
        $this->items->update($item->id, ['space_id' => $to->id, 'parent_id' => $parent?->id, 'name' => $name, 'storage_key' => $newKey]);
    }

    /** Copies bytes between two different storages, then deletes the originals. */
    private function transferTree(Item $item, Space $from, Space $to, string $newKey): void
    {
        $source = $this->storage($from);
        $target = $this->storage($to);

        if ($item->isFolder) {
            $target->createFolder($newKey);
            foreach (array_reverse($this->items->descendants($item)) as $child) {
                if ($child->isDeleted() || !str_starts_with($child->storageKey, $item->storageKey . '/')) {
                    continue; // Trashed items stay where they are.
                }
                $childKey = $newKey . substr($child->storageKey, strlen($item->storageKey));
                $child->isFolder ? $target->createFolder($childKey) : $this->transferFile($source, $child->storageKey, $target, $childKey);
            }
            $source->deleteFolder($item->storageKey);

            return;
        }

        $this->transferFile($source, $item->storageKey, $target, $newKey);
        $source->delete($item->storageKey);
    }

    private function transferFile(
        \Kneppetelt\Storage\StorageDriver $source,
        string $sourceKey,
        \Kneppetelt\Storage\StorageDriver $target,
        string $targetKey,
    ): void {
        $tmp = tempnam($this->tmpDir, 'xfer');
        if ($tmp === false) {
            throw new StorageException('Cannot create a temporary file.');
        }
        try {
            $out = fopen($tmp, 'wb');
            if ($out === false) {
                throw new StorageException('Cannot write a temporary file.');
            }
            try {
                $source->readTo($sourceKey, $out);
            } finally {
                fclose($out);
            }
            $target->putFile($targetKey, $tmp);
        } finally {
            @unlink($tmp);
        }
    }

    private function copyTree(User $user, Item $item, Space $from, Space $to, ?Item $folder, string $name): Item
    {
        $key = $this->keyFor($to, $folder, $name);
        $target = $this->storage($to);

        if (!$item->isFolder) {
            if ($from->storageId === $to->storageId) {
                $target->copy($item->storageKey, $key);
            } else {
                $this->transferFile($this->storage($from), $item->storageKey, $target, $key);
            }

            return $this->items->insert([
                'space_id' => $to->id, 'parent_id' => $folder?->id, 'name' => $name, 'storage_key' => $key,
                'size' => $item->size, 'mime_type' => $item->mimeType, 'sha256' => $item->sha256,
                'uploaded_by_user_id' => $user->id, 'classification' => $item->classification,
                'scan_status' => $item->scanStatus, 'scan_detail' => $item->scanDetail,
                'expires_at' => Expiry::forNewFile($to, $this->settings),
            ]);
        }

        $target->createFolder($key);
        $copy = $this->items->insert([
            'space_id' => $to->id, 'parent_id' => $folder?->id, 'name' => $name, 'is_folder' => true,
            'storage_key' => $key, 'uploaded_by_user_id' => $user->id, 'classification' => $item->classification,
        ]);
        foreach ($this->items->children($from->id, $item->id) as $child) {
            if ($child->isReleased()) {
                $this->copyTree($user, $child, $from, $to, $copy, $child->name);
            }
        }

        return $copy;
    }
}
