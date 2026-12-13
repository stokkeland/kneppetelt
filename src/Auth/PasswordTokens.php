<?php

declare(strict_types=1);

namespace Kneppetelt\Auth;

use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;

/**
 * One-time links for setting a password: invitations (72 hours) and
 * "forgot password" resets (1 hour). Only a keyed hash of the token is stored.
 */
final class PasswordTokens
{
    public const TTL_HOURS = ['invite' => 72, 'reset' => 1];

    public function __construct(
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly UserRepository $users,
    ) {
    }

    /** Creates a token for $user; earlier unused tokens of the same purpose stop working. */
    public function create(User $user, string $purpose): string
    {
        if (!isset(self::TTL_HOURS[$purpose])) {
            throw new \InvalidArgumentException("Unknown token purpose {$purpose}.");
        }

        $this->db->execute('DELETE FROM password_tokens WHERE user_id = ? AND purpose = ? AND used_at IS NULL', [$user->id, $purpose]);
        $token = Crypto::token();
        $this->db->execute(
            'INSERT INTO password_tokens (user_id, purpose, token_hash, expires_at, created_at)
             VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL ? HOUR, UTC_TIMESTAMP())',
            [$user->id, $purpose, $this->crypto->hash($token, 'password-token'), self::TTL_HOURS[$purpose]],
        );

        return $token;
    }

    /**
     * The user a valid, unused token belongs to, without using it up.
     *
     * @return array{user: User, purpose: string}|null
     */
    public function peek(string $token): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $token) !== 1) {
            return null;
        }
        $row = $this->db->fetchOne(
            'SELECT user_id, purpose FROM password_tokens WHERE token_hash = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()',
            [$this->crypto->hash($token, 'password-token')],
        );
        if ($row === null) {
            return null;
        }
        $user = $this->users->find((int) $row['user_id']);

        return $user === null || $user->status === 'disabled' ? null : ['user' => $user, 'purpose' => (string) $row['purpose']];
    }

    /** Marks a token used. Returns false if it was already used (another request won). */
    public function consume(string $token): bool
    {
        return $this->db->execute(
            'UPDATE password_tokens SET used_at = UTC_TIMESTAMP() WHERE token_hash = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()',
            [$this->crypto->hash($token, 'password-token')],
        ) === 1;
    }

    /** Ends every open token of a user (e.g. when disabled). */
    public function revokeAll(User $user): void
    {
        $this->db->execute('DELETE FROM password_tokens WHERE user_id = ? AND used_at IS NULL', [$user->id]);
    }

    /** Removes used and expired tokens. Run by cron. */
    public function purge(): int
    {
        return $this->db->execute(
            'DELETE FROM password_tokens WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 1 DAY OR used_at < UTC_TIMESTAMP() - INTERVAL 1 DAY',
        );
    }
}
