<?php

declare(strict_types=1);

namespace Kneppetelt\Files;

use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;

/** Reads and writes `items`. Rules live in {@see FileService}. */
final class ItemRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function find(int $id): ?Item
    {
        $row = $this->db->fetchOne('SELECT * FROM items WHERE id = ?', [$id]);

        return $row === null ? null : Item::fromRow($row);
    }

    public function findByUuid(string $uuid): ?Item
    {
        $row = $this->db->fetchOne('SELECT * FROM items WHERE uuid = ?', [$uuid]);

        return $row === null ? null : Item::fromRow($row);
    }

    /** The live item called $name in a folder (or the space root when $parentId is null). */
    public function childByName(int $spaceId, ?int $parentId, string $name): ?Item
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM items WHERE space_id = ? AND parent_key = ? AND name = ? AND deleted_at IS NULL',
            [$spaceId, $parentId ?? 0, $name],
        );

        return $row === null ? null : Item::fromRow($row);
    }

    /**
     * Live items in a folder, folders first. With $ownerId, only that user's items.
     *
     * @return list<Item>
     */
    public function children(int $spaceId, ?int $parentId, ?int $ownerId = null): array
    {
        $sql = 'SELECT * FROM items WHERE space_id = ? AND parent_key = ? AND deleted_at IS NULL';
        $params = [$spaceId, $parentId ?? 0];
        if ($ownerId !== null) {
            $sql .= ' AND (uploaded_by_user_id = ? OR received_for_user_id = ?)';
            array_push($params, $ownerId, $ownerId);
        }

        return array_map(Item::fromRow(...), $this->db->fetchAll($sql . ' ORDER BY is_folder DESC, name LIMIT 5000', $params));
    }

    /**
     * Items deleted on their own (not as part of a deleted folder), newest first.
     *
     * @return list<Item>
     */
    public function trash(int $spaceId, ?int $ownerId = null): array
    {
        $sql = 'SELECT i.* FROM items i LEFT JOIN items p ON p.id = i.parent_id
                WHERE i.space_id = ? AND i.deleted_at IS NOT NULL
                  AND (p.id IS NULL OR p.deleted_at IS NULL OR p.deleted_at <> i.deleted_at)
                  AND (i.scan_status IS NULL OR i.scan_status <> \'infected\')';
        $params = [$spaceId];
        if ($ownerId !== null) {
            $sql .= ' AND (i.uploaded_by_user_id = ? OR i.received_for_user_id = ?)';
            array_push($params, $ownerId, $ownerId);
        }

        return array_map(Item::fromRow(...), $this->db->fetchAll($sql . ' ORDER BY i.deleted_at DESC LIMIT 1000', $params));
    }

    /**
     * The folder chain from the space root down to (not including) $item.
     *
     * @return list<Item>
     */
    public function ancestors(Item $item): array
    {
        $chain = [];
        $parentId = $item->parentId;
        for ($depth = 0; $parentId !== null && $depth < 100; $depth++) {
            $parent = $this->find($parentId);
            if ($parent === null) {
                break;
            }
            array_unshift($chain, $parent);
            $parentId = $parent->parentId;
        }

        return $chain;
    }

    /**
     * Every item below a folder (all depths), deepest first.
     *
     * @return list<Item>
     */
    public function descendants(Item $folder): array
    {
        $rows = $this->db->fetchAll(
            'WITH RECURSIVE tree AS (
                SELECT id, 1 AS depth FROM items WHERE parent_id = ?
                UNION ALL
                SELECT i.id, t.depth + 1 FROM items i JOIN tree t ON i.parent_id = t.id WHERE t.depth < 100
             )
             SELECT items.* FROM items JOIN tree ON tree.id = items.id ORDER BY tree.depth DESC',
            [$folder->id],
        );

        return array_map(Item::fromRow(...), $rows);
    }

    /**
     * Finds a live item by its path of names below the space root; null for the root itself.
     * Throws OutOfBoundsException if a name on the way does not exist.
     *
     * @param list<string> $names
     */
    public function byPath(int $spaceId, array $names): ?Item
    {
        $item = null;
        foreach ($names as $name) {
            $item = $this->childByName($spaceId, $item?->id, (string) $name);
            if ($item === null) {
                throw new \OutOfBoundsException('No such item.');
            }
        }

        return $item;
    }

    /** @param array<string, mixed> $values */
    public function insert(array $values): Item
    {
        $this->db->execute(
            'INSERT INTO items (uuid, space_id, parent_id, name, is_folder, storage_key, size, mime_type, sha256,
                uploaded_by_user_id, received_for_user_id, received_via_request_id, received_from_recipient_id,
                classification, scan_status, scan_detail, scanned_at, expires_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, IF(? IS NULL, NULL, UTC_TIMESTAMP()), ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [
                Crypto::uuid(),
                $values['space_id'],
                $values['parent_id'] ?? null,
                $values['name'],
                (int) ($values['is_folder'] ?? false),
                $values['storage_key'],
                $values['size'] ?? 0,
                $values['mime_type'] ?? null,
                $values['sha256'] ?? null,
                $values['uploaded_by_user_id'] ?? null,
                $values['received_for_user_id'] ?? null,
                $values['received_via_request_id'] ?? null,
                $values['received_from_recipient_id'] ?? null,
                $values['classification'] ?? null,
                $values['scan_status'] ?? null,
                $values['scan_detail'] ?? null,
                in_array($values['scan_status'] ?? null, ['clean', 'infected'], true) ? 1 : null,
                $values['expires_at'] ?? null,
            ],
        );

        return $this->find((int) $this->db->pdo()->lastInsertId()) ?? throw new \RuntimeException('Item insert failed.');
    }

    /** @param array<string, mixed> $values */
    public function update(int $id, array $values): void
    {
        $allowed = ['space_id', 'parent_id', 'name', 'storage_key', 'size', 'mime_type', 'sha256', 'classification',
            'scan_status', 'scan_detail', 'scanned_at', 'deleted_at', 'deleted_by_user_id', 'expires_at', 'expiry_warned_at'];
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
            $this->db->execute('UPDATE items SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE id = ?', $params);
        }
    }

    /** Rewrites storage keys starting with $oldPrefix (and moves them to $spaceId) for a folder's descendants. */
    public function rekeyDescendants(Item $folder, string $oldPrefix, string $newPrefix, int $spaceId): void
    {
        foreach ($this->descendants($folder) as $child) {
            if (str_starts_with($child->storageKey, $oldPrefix . '/')) {
                $this->update($child->id, [
                    'storage_key' => $newPrefix . substr($child->storageKey, strlen($oldPrefix)),
                    'space_id' => $spaceId,
                ]);
            }
        }
    }

    public function deleteRow(int $id): void
    {
        $this->db->execute('DELETE FROM items WHERE id = ?', [$id]);
    }

    /** @return list<Item> files waiting for a virus scan, oldest first */
    public function pendingScan(int $limit): array
    {
        return array_map(Item::fromRow(...), $this->db->fetchAll(
            "SELECT * FROM items WHERE scan_status = 'pending' AND deleted_at IS NULL ORDER BY id LIMIT " . max(1, $limit),
        ));
    }

    /**
     * Items in the trash longer than $days, as deletion roots (not their descendants).
     *
     * @return list<Item>
     */
    public function expiredTrash(int $days, int $limit = 500): array
    {
        return array_map(Item::fromRow(...), $this->db->fetchAll(
            'SELECT i.* FROM items i LEFT JOIN items p ON p.id = i.parent_id
             WHERE i.deleted_at IS NOT NULL AND i.deleted_at < UTC_TIMESTAMP() - INTERVAL ? DAY
               AND (p.id IS NULL OR p.deleted_at IS NULL OR p.deleted_at <> i.deleted_at)
             ORDER BY i.id LIMIT ' . max(1, $limit),
            [$days],
        ));
    }

    /**
     * Live folders in the given spaces, for "move to" lists.
     *
     * @param list<int> $spaceIds
     * @return list<Item>
     */
    public function folders(array $spaceIds, int $limit = 2000): array
    {
        if ($spaceIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($spaceIds), '?'));

        return array_map(Item::fromRow(...), $this->db->fetchAll(
            "SELECT * FROM items WHERE is_folder = 1 AND deleted_at IS NULL AND space_id IN ({$marks})
             ORDER BY space_id, storage_key LIMIT " . $limit,
            $spaceIds,
        ));
    }
}
