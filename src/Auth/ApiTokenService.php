<?php

declare(strict_types=1);

namespace Kneppetelt\Auth;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\UserError;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;

/**
 * Personal API tokens: for the command-line tool (`--token` or
 * KNEPPETELT_TOKEN) and for scripts calling /api with "Authorization: Bearer".
 *
 * A token acts as its owner, with the owner's current rights, so every action
 * is authorized and audited as that person. "read" tokens cannot change
 * anything. Tokens always expire, and only a keyed hash is stored.
 *
 * @phpstan-type Token array{id: int, uuid: string, user_id: int, name: string, scope: string, expires_at: string,
 *     last_used_at: ?string, last_used_ip: ?string, revoked_at: ?string, created_at: string}
 */
final class ApiTokenService
{
    public const PREFIX = 'knp_';
    public const SCOPES = ['read', 'write'];
    public const MAX_DAYS = 365;

    /** Most live tokens one person may have. */
    private const MAX_PER_USER = 20;

    public function __construct(
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly UserRepository $users,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * Creates a token for $owner and returns it. The token itself is shown once and never stored.
     *
     * @return array{token: string, uuid: string, expires_at: string}
     */
    public function create(User $owner, string $name, string $scope, int $days, Actor $actor): array
    {
        if (!$owner->isCorp() || !$owner->isActive()) {
            // Guests share and receive through links; they have no use for the CLI.
            throw new UserError('token.error.not_allowed');
        }
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new UserError('token.error.name');
        }
        if (!in_array($scope, self::SCOPES, true)) {
            throw new UserError('token.error.scope');
        }
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new UserError('token.error.days', ['max' => self::MAX_DAYS]);
        }
        if (count($this->liveFor($owner->id)) >= self::MAX_PER_USER) {
            throw new UserError('token.error.too_many', ['max' => self::MAX_PER_USER]);
        }

        $token = self::PREFIX . Crypto::token();
        $uuid = Crypto::uuid();
        $expires = gmdate('Y-m-d H:i:s', time() + $days * 86400);
        $this->db->execute(
            'INSERT INTO api_tokens (uuid, user_id, name, token_hash, scope, expires_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
            [$uuid, $owner->id, $name, $this->crypto->hash($token, 'api-token'), $scope, $expires],
        );
        $this->audit->record($actor, 'token.create', 'user', $owner->uuid, [
            'token' => $uuid, 'name' => $name, 'scope' => $scope, 'expires_at' => $expires,
        ]);

        return ['token' => $token, 'uuid' => $uuid, 'expires_at' => $expires];
    }

    /**
     * The user and scope for a presented token, or null. Unknown, expired and
     * revoked tokens, and tokens of disabled users, are all refused the same way.
     *
     * @return array{user: User, scope: string, token: string}|null
     */
    public function authenticate(string $token, ?string $ip = null): ?array
    {
        if (!str_starts_with($token, self::PREFIX) || strlen($token) > 100) {
            return null;
        }
        $row = $this->db->fetchOne(
            'SELECT * FROM api_tokens WHERE token_hash = ? AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP()',
            [$this->crypto->hash($token, 'api-token')],
        );
        if ($row === null) {
            return null;
        }
        $user = $this->users->find((int) $row['user_id']);
        if ($user === null || !$user->isActive() || $user->isLocked() || !$user->isCorp()) {
            return null;
        }
        // Record use at most once a minute, to keep writes down for scripts.
        if ($row['last_used_at'] === null || strtotime((string) $row['last_used_at'] . ' UTC') < time() - 60) {
            $this->db->execute(
                'UPDATE api_tokens SET last_used_at = UTC_TIMESTAMP(), last_used_ip = ? WHERE id = ?',
                [$ip === null ? null : substr($ip, 0, 45), $row['id']],
            );
        }

        return ['user' => $user, 'scope' => (string) $row['scope'], 'token' => (string) $row['uuid']];
    }

    /** @return list<Token> live tokens of a user, newest first */
    public function liveFor(int $userId): array
    {
        return array_map($this->shape(...), $this->db->fetchAll(
            'SELECT * FROM api_tokens WHERE user_id = ? AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP() ORDER BY created_at DESC',
            [$userId],
        ));
    }

    /** Revokes one of $by's own tokens, or any token when $by is an admin (null: the local CLI). */
    public function revoke(?User $by, string $uuid, Actor $actor): void
    {
        $row = $this->db->fetchOne('SELECT * FROM api_tokens WHERE uuid = ? AND revoked_at IS NULL', [$uuid]);
        if ($row === null || ($by !== null && !$by->isAdmin() && (int) $row['user_id'] !== $by->id)) {
            throw new UserError('token.error.not_found');
        }
        $this->db->execute('UPDATE api_tokens SET revoked_at = UTC_TIMESTAMP() WHERE id = ?', [$row['id']]);
        $owner = $this->users->find((int) $row['user_id']);
        $this->audit->record($actor, 'token.revoke', 'user', $owner?->uuid, ['token' => $uuid, 'name' => $row['name']]);
    }

    /** Revokes every token of a user, e.g. when the account is disabled. Returns how many. */
    public function revokeAllFor(User $user, Actor $actor): int
    {
        $count = $this->db->execute(
            'UPDATE api_tokens SET revoked_at = UTC_TIMESTAMP() WHERE user_id = ? AND revoked_at IS NULL',
            [$user->id],
        );
        if ($count > 0) {
            $this->audit->record($actor, 'token.revoke_all', 'user', $user->uuid, ['count' => $count]);
        }

        return $count;
    }

    /** Deletes tokens that ended over 90 days ago. Run by cron. */
    public function purge(): int
    {
        return $this->db->execute(
            'DELETE FROM api_tokens WHERE (revoked_at IS NOT NULL AND revoked_at < UTC_TIMESTAMP() - INTERVAL 90 DAY)
                OR expires_at < UTC_TIMESTAMP() - INTERVAL 90 DAY',
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return Token
     */
    private function shape(array $row): array
    {
        $opt = static fn (string $k): ?string => $row[$k] === null ? null : (string) $row[$k];

        return [
            'id' => (int) $row['id'], 'uuid' => (string) $row['uuid'], 'user_id' => (int) $row['user_id'],
            'name' => (string) $row['name'], 'scope' => (string) $row['scope'], 'expires_at' => (string) $row['expires_at'],
            'last_used_at' => $opt('last_used_at'), 'last_used_ip' => $opt('last_used_ip'), 'revoked_at' => $opt('revoked_at'),
            'created_at' => (string) $row['created_at'],
        ];
    }
}
