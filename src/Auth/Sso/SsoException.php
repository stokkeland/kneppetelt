<?php

declare(strict_types=1);

namespace Kneppetelt\Auth\Sso;

/**
 * A sign-in through an identity provider failed. $reason is a short code for
 * the audit log; the user only sees a generic message.
 */
final class SsoException extends \RuntimeException
{
    /** @param array<string, string|int> $details safe to log: never tokens or secrets */
    public function __construct(public readonly string $reason, public readonly array $details = [])
    {
        parent::__construct('Sign-in failed: ' . $reason);
    }
}
