<?php

declare(strict_types=1);

namespace Kneppetelt\Users;

/** A row from the `users` table. */
final class User
{
    public const TYPES = ['admin', 'staff', 'guest'];
    public const STATUSES = ['invited', 'active', 'disabled'];

    public function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly string $email,
        public readonly ?string $displayName,
        public readonly string $type,
        public readonly string $status,
        public readonly ?string $passwordHash,
        public readonly ?bool $mfaRequired,
        public readonly bool $breakGlass,
        public readonly ?int $sponsorGroupId,
        public readonly ?string $theme,
        public readonly ?string $timezone,
        public readonly ?string $lastLoginAt,
        public readonly int $failedLoginCount,
        public readonly ?string $lockedUntil,
        public readonly string $createdAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (string) $row['uuid'],
            (string) $row['email'],
            $row['display_name'] === null ? null : (string) $row['display_name'],
            (string) $row['user_type'],
            (string) $row['status'],
            $row['password_hash'] === null ? null : (string) $row['password_hash'],
            $row['mfa_required'] === null ? null : (bool) $row['mfa_required'],
            (bool) $row['break_glass'],
            isset($row['sponsor_group_id']) ? (int) $row['sponsor_group_id'] : null,
            $row['theme'] === null ? null : (string) $row['theme'],
            isset($row['timezone']) ? (string) $row['timezone'] : null,
            $row['last_login_at'] === null ? null : (string) $row['last_login_at'],
            (int) $row['failed_login_count'],
            $row['locked_until'] === null ? null : (string) $row['locked_until'],
            (string) $row['created_at'],
        );
    }

    public function isCorp(): bool
    {
        return $this->type === 'admin' || $this->type === 'staff';
    }

    public function isGuest(): bool
    {
        return $this->type === 'guest';
    }

    public function isAdmin(): bool
    {
        return $this->type === 'admin';
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isLocked(): bool
    {
        return $this->lockedUntil !== null && strtotime($this->lockedUntil . ' UTC') > time();
    }

    /** Name to show: the display name, or the email when there is none. */
    public function name(): string
    {
        return $this->displayName !== null && $this->displayName !== '' ? $this->displayName : $this->email;
    }
}
