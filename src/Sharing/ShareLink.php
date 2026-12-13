<?php

declare(strict_types=1);

namespace Kneppetelt\Sharing;

/** A row from `share_links`. */
final class ShareLink
{
    public function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly int $spaceId,
        public readonly int $createdBy,
        public readonly string $mode,
        public readonly string $classification,
        public readonly string $title,
        public readonly ?string $message,
        public readonly string $expiresAt,
        public readonly ?int $maxTotal,
        public readonly ?int $maxPerWindow,
        public readonly ?int $windowSeconds,
        public readonly ?int $maxPerRecipient,
        public readonly bool $verifyEmail,
        public readonly ?string $publicTokenEnc,
        public readonly ?string $passphraseHash,
        public readonly bool $notifyOnDownload,
        public readonly ?string $endedAt,
        public readonly ?string $endedReason,
        public readonly string $createdAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $int = static fn (string $k): ?int => $row[$k] === null ? null : (int) $row[$k];
        $str = static fn (string $k): ?string => $row[$k] === null ? null : (string) $row[$k];

        return new self(
            (int) $row['id'],
            (string) $row['uuid'],
            (int) $row['space_id'],
            (int) $row['created_by'],
            (string) $row['mode'],
            (string) $row['classification'],
            (string) $row['title'],
            $str('message'),
            (string) $row['expires_at'],
            $int('max_downloads_total'),
            $int('max_downloads_per_window'),
            $int('window_seconds'),
            $int('max_downloads_per_recipient'),
            (bool) $row['verify_email'],
            $str('public_token_enc'),
            $str('passphrase_hash'),
            (bool) $row['notify_on_download'],
            $str('ended_at'),
            $str('ended_reason'),
            (string) $row['created_at'],
        );
    }

    public function isSensitive(): bool
    {
        return $this->classification === 'sensitive';
    }

    /** Still usable: not ended and not past its expiry. */
    public function isLive(): bool
    {
        return $this->endedAt === null && strtotime($this->expiresAt . ' UTC') > time();
    }

    /** Why the link no longer works, or null if it does. */
    public function endState(): ?string
    {
        if ($this->endedReason !== null) {
            return $this->endedReason;
        }

        return strtotime($this->expiresAt . ' UTC') <= time() ? 'expired' : null;
    }
}
