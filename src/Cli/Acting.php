<?php

declare(strict_types=1);

namespace Kneppetelt\Cli;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Auth\ApiTokenService;
use Kneppetelt\Core\App;
use Kneppetelt\Core\UserError;
use Kneppetelt\Users\User;

/**
 * Who a command acts as. With a personal API token (`--token` or the
 * KNEPPETELT_TOKEN environment variable) it acts as the token's owner, with
 * their rights, and is audited under their name. Without one it is the local
 * system (shell access as the web user), audited as `cli`.
 *
 * Staff actions (sharing, requests, files) need a token, because rights
 * belong to people. Admin actions work either way, but a token must belong
 * to an admin. See docs/plan/07-operations.md ("CLI").
 */
final class Acting
{
    private function __construct(
        public readonly ?User $user,
        public readonly string $scope,
        public readonly Actor $actor,
    ) {
    }

    public static function resolve(Input $input, App $app): self
    {
        $token = $input->option('token') ?? (getenv('KNEPPETELT_TOKEN') ?: null);
        if ($token === null || $token === '') {
            return new self(null, 'write', Actor::cli());
        }
        $found = $app->services->get(ApiTokenService::class)->authenticate($token);
        if ($found === null) {
            throw new UserError('token.error.invalid');
        }

        return new self($found['user'], $found['scope'], Actor::user($found['user']));
    }

    /** The token owner; staff actions cannot run as the anonymous local system. */
    public function requireUser(): User
    {
        return $this->user ?? throw new UserError('cli.error.token_required');
    }

    /** Admin actions: the local system, or a token of an admin. */
    public function requireAdmin(): void
    {
        if ($this->user !== null && !$this->user->isAdmin()) {
            throw new UserError('cli.error.admin_only');
        }
    }

    /** Commands that change something refuse read-only tokens. */
    public function requireWrite(): void
    {
        if ($this->scope !== 'write') {
            throw new UserError('token.error.read_only');
        }
    }

    /**
     * $value, or a UserError with $key when it is null.
     *
     * @template T
     * @param T|null $value
     * @return T
     */
    public static function must(mixed $value, string $key): mixed
    {
        if ($value === null) {
            throw new UserError($key);
        }

        return $value;
    }
}
