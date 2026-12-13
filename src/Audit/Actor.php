<?php

declare(strict_types=1);

namespace Kneppetelt\Audit;

use Kneppetelt\Core\Request;
use Kneppetelt\Core\SessionManager;
use Kneppetelt\Users\User;

/** Who performed an action, for the audit log. */
final class Actor
{
    private function __construct(
        public readonly string $type,
        public readonly ?int $userId = null,
        public readonly ?string $label = null,
        public readonly ?string $ip = null,
        public readonly ?string $userAgent = null,
    ) {
    }

    public static function user(User $user, ?Request $request = null): self
    {
        return new self('user', $user->id, $user->email, ...self::client($request));
    }

    /** A visitor who is not (yet) logged in, e.g. a failed login. $label may name the email tried. */
    public static function anonymous(?Request $request, ?string $label = null): self
    {
        return new self('anonymous', null, $label, ...self::client($request));
    }

    /** Someone on the server running bin/kneppetelt. */
    public static function cli(): self
    {
        $user = getenv('SUDO_USER') ?: getenv('USER') ?: getenv('USERNAME') ?: null;

        return new self('cli', null, is_string($user) ? 'shell:' . $user : null);
    }

    public static function cron(): self
    {
        return new self('cron');
    }

    public static function system(): self
    {
        return new self('system');
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function client(?Request $request): array
    {
        if ($request === null) {
            return [null, null];
        }
        $agent = $request->header('User-Agent');

        return [SessionManager::clientIp($request), $agent === null ? null : mb_substr($agent, 0, 255)];
    }
}
