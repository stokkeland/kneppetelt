<?php

declare(strict_types=1);

namespace Kneppetelt\Receiving;

/** A row from `upload_requests`. */
final class UploadRequest
{
    /** @param list<string>|null $extensions */
    public function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly int $spaceId,
        public readonly ?int $folderId,
        public readonly int $createdBy,
        public readonly string $mode,
        public readonly bool $verifyEmail,
        public readonly string $classification,
        public readonly string $title,
        public readonly ?string $message,
        public readonly string $expiresAt,
        public readonly ?int $maxFiles,
        public readonly ?int $maxBytesTotal,
        public readonly ?int $maxFileBytes,
        public readonly ?array $extensions,
        public readonly ?string $publicTokenEnc,
        public readonly ?string $endedAt,
        public readonly ?string $endedReason,
        public readonly string $createdAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $int = static fn (string $k): ?int => $row[$k] === null ? null : (int) $row[$k];
        $ext = $row['allowed_extensions'] === null || $row['allowed_extensions'] === ''
            ? null : explode(',', (string) $row['allowed_extensions']);

        return new self(
            (int) $row['id'],
            (string) $row['uuid'],
            (int) $row['space_id'],
            $int('folder_id'),
            (int) $row['created_by'],
            (string) $row['mode'],
            (bool) $row['verify_email'],
            (string) $row['classification'],
            (string) $row['title'],
            $row['message'] === null ? null : (string) $row['message'],
            (string) $row['expires_at'],
            $int('max_files'),
            $int('max_bytes_total'),
            $int('max_file_bytes'),
            $ext,
            $row['public_token_enc'] === null ? null : (string) $row['public_token_enc'],
            $row['ended_at'] === null ? null : (string) $row['ended_at'],
            $row['ended_reason'] === null ? null : (string) $row['ended_reason'],
            (string) $row['created_at'],
        );
    }

    public function isSensitive(): bool
    {
        return $this->classification === 'sensitive';
    }

    public function isLive(): bool
    {
        return $this->endedAt === null && strtotime($this->expiresAt . ' UTC') > time();
    }

    public function endState(): ?string
    {
        return $this->endedReason ?? (strtotime($this->expiresAt . ' UTC') <= time() ? 'expired' : null);
    }
}
