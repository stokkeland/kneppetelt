<?php

declare(strict_types=1);

namespace Kneppetelt\Files;

/** A row from `spaces`: a folder root inside a storage. */
final class Space
{
    public function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly string $slug,
        public readonly string $name,
        public readonly ?string $description,
        public readonly int $storageId,
        public readonly string $rootPath,
        public readonly string $kind,
        public readonly string $classification,
        public readonly ?int $quotaBytes,
        public readonly ?int $quotaWarnedPercent,
        public readonly ?string $archivedAt,
        /** Files are also added to its folder from outside, e.g. over SFTP. */
        public readonly bool $externalUploads = false,
        /** Days until a new file expires here; null = the site default, 0 = never. */
        public readonly ?int $defaultExpiryDays = null,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (string) $row['uuid'],
            (string) $row['slug'],
            (string) $row['name'],
            $row['description'] === null ? null : (string) $row['description'],
            (int) $row['storage_id'],
            (string) $row['root_path'],
            (string) $row['kind'],
            (string) $row['classification'],
            $row['quota_bytes'] === null ? null : (int) $row['quota_bytes'],
            $row['quota_warned_percent'] === null ? null : (int) $row['quota_warned_percent'],
            $row['archived_at'] === null ? null : (string) $row['archived_at'],
            (bool) ($row['external_uploads'] ?? false),
            isset($row['default_expiry_days']) ? (int) $row['default_expiry_days'] : null,
        );
    }

    public function isSensitive(): bool
    {
        return $this->classification === 'sensitive';
    }

    public function isInbox(): bool
    {
        return $this->kind === 'inbox';
    }
}
