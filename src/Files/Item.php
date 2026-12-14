<?php

declare(strict_types=1);

namespace Kneppetelt\Files;

/** A row from `items`: one file or folder in a space. */
final class Item
{
    public function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly int $spaceId,
        public readonly ?int $parentId,
        public readonly string $name,
        public readonly bool $isFolder,
        public readonly string $storageKey,
        public readonly int $size,
        public readonly ?string $mimeType,
        public readonly ?string $sha256,
        public readonly ?int $uploadedBy,
        public readonly ?string $classification,
        public readonly ?string $scanStatus,
        public readonly ?string $scanDetail,
        public readonly ?string $deletedAt,
        public readonly string $createdAt,
        public readonly string $updatedAt,
        /** Received through an upload request: the person who asked for it. */
        public readonly ?int $receivedFor = null,
        public readonly ?int $receivedViaRequest = null,
        /** UTC; null when the file never expires (and for folders). */
        public readonly ?string $expiresAt = null,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $string = static fn (string $key): ?string => $row[$key] === null ? null : (string) $row[$key];

        return new self(
            (int) $row['id'],
            (string) $row['uuid'],
            (int) $row['space_id'],
            $row['parent_id'] === null ? null : (int) $row['parent_id'],
            (string) $row['name'],
            (bool) $row['is_folder'],
            (string) $row['storage_key'],
            (int) $row['size'],
            $string('mime_type'),
            $string('sha256'),
            $row['uploaded_by_user_id'] === null ? null : (int) $row['uploaded_by_user_id'],
            $string('classification'),
            $string('scan_status'),
            $string('scan_detail'),
            $string('deleted_at'),
            (string) $row['created_at'],
            (string) $row['updated_at'],
            isset($row['received_for_user_id']) ? (int) $row['received_for_user_id'] : null,
            isset($row['received_via_request_id']) ? (int) $row['received_via_request_id'] : null,
            isset($row['expires_at']) ? (string) $row['expires_at'] : null,
        );
    }

    /** Files can be downloaded once scanned clean, or when scanning was skipped. */
    public function isReleased(): bool
    {
        return $this->isFolder || $this->scanStatus === 'clean' || $this->scanStatus === 'skipped';
    }

    public function isDeleted(): bool
    {
        return $this->deletedAt !== null;
    }
}
