<?php

declare(strict_types=1);

namespace Kneppetelt\Files;

use Kneppetelt\Users\User;

/**
 * Who an upload in progress belongs to: a signed-in user, or (for people
 * uploading through a request without an account) their browser session,
 * identified by a keyed hash.
 */
final class UploadOwner
{
    private function __construct(
        public readonly ?int $userId,
        public readonly ?string $sessionHash,
    ) {
    }

    public static function user(User $user): self
    {
        return new self($user->id, null);
    }

    public static function session(string $hash): self
    {
        return new self(null, $hash);
    }
}
