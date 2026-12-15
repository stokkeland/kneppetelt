<?php

declare(strict_types=1);

namespace Kneppetelt\Files;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\Settings;
use Kneppetelt\Storage\StorageException;
use Kneppetelt\Storage\StorageService;

/**
 * Tidies inbox spaces. Every upload request makes a folder, and once its files are
 * moved on or have expired the empty folder is only in the way. Cron moves such
 * folders to the trash, so a folder someone still wanted can be restored.
 *
 * A folder goes only when nothing can be lost:
 * - it is not new or recently changed (`items.empty_inbox_folder_days`; 0 = off)
 * - nothing is in it, at any depth, except folders that may go too. Files in the
 *   trash count as something: restoring them needs the folder
 * - no open upload request or unfinished upload uses it
 * - the storage holds no files there that the app does not know about. Inboxes that
 *   get files over SFTP are left alone altogether
 */
final class InboxCleanup
{
    public function __construct(
        private readonly Database $db,
        private readonly ItemRepository $items,
        private readonly SpaceRepository $spaces,
        private readonly FileService $files,
        private readonly StorageService $storages,
        private readonly Settings $settings,
    ) {
    }

    /** Moves empty inbox folders to the trash. Run by cron. Returns how many (with the folders inside them). */
    public function trashEmptyFolders(): int
    {
        $days = (int) $this->settings->get('items.empty_inbox_folder_days', 7);
        if ($days <= 0) {
            return 0;
        }
        // Folders that may go if everything inside them may go too. Parents sort before children.
        $rows = $this->db->fetchAll(
            "SELECT f.* FROM items f JOIN spaces s ON s.id = f.space_id
             WHERE s.kind = 'inbox' AND s.archived_at IS NULL AND s.external_uploads = 0
               AND f.is_folder = 1 AND f.deleted_at IS NULL
               AND GREATEST(f.created_at, f.updated_at) < UTC_TIMESTAMP() - INTERVAL ? DAY
               AND NOT EXISTS (SELECT 1 FROM upload_requests r
                               WHERE r.folder_id = f.id AND r.ended_at IS NULL AND r.expires_at > UTC_TIMESTAMP())
               AND NOT EXISTS (SELECT 1 FROM upload_sessions u WHERE u.parent_id = f.id AND u.status = 'receiving')
             ORDER BY f.space_id, f.storage_key",
            [$days],
        );
        $candidates = [];
        foreach ($rows as $row) {
            $candidates[(int) $row['id']] = Item::fromRow($row);
        }

        $count = 0;
        $done = [];
        foreach ($candidates as $id => $folder) {
            if (isset($done[$id])) {
                continue; // Went with its parent.
            }
            $inside = array_map(static fn (Item $i): int => $i->id, $this->items->descendants($folder));
            if (array_diff($inside, array_keys($candidates)) !== [] || !$this->isEmptyInStorage($folder)) {
                continue;
            }
            try {
                $this->files->trashEmptyFolder($folder, Actor::cron());
            } catch (StorageException) {
                continue; // Try again next run.
            }
            $count += 1 + count($inside);
            foreach ($inside as $child) {
                $done[$child] = true;
            }
        }

        return $count;
    }

    private function isEmptyInStorage(Item $folder): bool
    {
        $space = $this->spaces->find($folder->spaceId);
        if ($space === null) {
            return false;
        }
        try {
            foreach ($this->storages->driver($space->storageId)->listTree($folder->storageKey) as $entry) {
                if (!$entry['isFolder']) {
                    return false;
                }
            }
        } catch (StorageException) {
            return false;
        }

        return true;
    }
}
