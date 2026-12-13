<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Loads and saves {@see Session}s in the `sessions` table.
 *
 * Cookie: `__Host-kneppetelt` at a domain root over HTTPS, `__Secure-kneppetelt`
 * (with the subdirectory as Path) in a subdirectory, and a plain name without
 * Secure only when testing over plain HTTP.
 *
 * Timeouts (settings): idle 30 min for corp users, 15 min for guests and
 * anonymous visitors; absolute 12 hours.
 */
final class SessionManager
{
    private const TOUCH_INTERVAL = 60;

    public function __construct(
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Settings $settings,
        private readonly Url $url,
        private readonly bool $https,
    ) {
    }

    public function cookieName(): string
    {
        if (!$this->https) {
            return 'kneppetelt_session';
        }

        return $this->url->basePath() === '' ? '__Host-kneppetelt' : '__Secure-kneppetelt';
    }

    /** Name of the cookie that marks a remembered device (see MfaService). */
    public function deviceCookieName(): string
    {
        return ($this->https ? ($this->url->basePath() === '' ? '__Host-' : '__Secure-') : '') . 'kneppetelt_device';
    }

    /** @return array{expires: int, path: string, secure: bool, httponly: bool, samesite: string} */
    public function deviceCookieOptions(int $expires): array
    {
        return $this->cookieOptions($expires);
    }

    /** Loads the session named by the request cookie, or starts a new (unsaved) one. */
    public function load(Request $request): Session
    {
        $token = $request->cookies[$this->cookieName()] ?? null;
        if (is_string($token) && preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1) {
            $row = $this->db->fetchOne(
                'SELECT user_id, mfa_passed, data, created_at, last_seen_at FROM sessions WHERE id = ? AND expires_at > UTC_TIMESTAMP()',
                [$this->id($token)],
            );
            if ($row !== null) {
                $data = json_decode((string) $row['data'], true);

                return new Session(
                    $token,
                    $row['user_id'] === null ? null : (int) $row['user_id'],
                    (bool) $row['mfa_passed'],
                    is_array($data) ? $data : [],
                    false,
                    new \DateTimeImmutable((string) $row['created_at'], new \DateTimeZone('UTC')),
                    new \DateTimeImmutable((string) $row['last_seen_at'], new \DateTimeZone('UTC')),
                );
            }
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return new Session(Crypto::token(), null, false, [], true, $now, $now);
    }

    /**
     * Persists the session if needed and sets or clears the cookie on $response.
     * $userType decides the idle timeout ('admin'/'staff' = corp, else short).
     */
    public function save(Session $session, Response $response, Request $request, ?string $userType): void
    {
        if ($session->isDestroyed()) {
            if (!$session->isNew) {
                $this->db->execute('DELETE FROM sessions WHERE id = ?', [$this->id($session->token())]);
            }
            $response->setCookie($this->cookieName(), '', $this->cookieOptions(time() - 3600));

            return;
        }

        $oldId = $this->id($session->token());
        if ($session->needsRegeneration()) {
            if (!$session->isNew) {
                $this->db->execute('DELETE FROM sessions WHERE id = ?', [$oldId]);
            }
            $session->regenerated(Crypto::token());
        }

        $isNewRow = $session->isNew || $this->id($session->token()) !== $oldId;
        // Anonymous sessions are only stored once they hold something (e.g. a CSRF token).
        if ($isNewRow && $session->data() === [] && $session->userId() === null) {
            return;
        }

        $touchDue = time() - $session->lastSeenAt->getTimestamp() >= self::TOUCH_INTERVAL;
        if (!$isNewRow && !$session->isDirty() && !$touchDue) {
            return;
        }

        $idleMinutes = in_array($userType, ['admin', 'staff'], true)
            ? (int) $this->settings->get('session.idle_minutes_corp', 30)
            : (int) $this->settings->get('session.idle_minutes_guest', 15);
        $absoluteHours = (int) $this->settings->get('session.absolute_hours', 12);

        $createdAt = $isNewRow ? new \DateTimeImmutable('now', new \DateTimeZone('UTC')) : $session->createdAt;
        $expires = min(time() + $idleMinutes * 60, $createdAt->getTimestamp() + $absoluteHours * 3600);
        $data = json_encode($session->data(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($isNewRow) {
            $this->db->execute(
                'INSERT INTO sessions (id, user_id, mfa_passed, data, ip, user_agent, created_at, last_seen_at, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), FROM_UNIXTIME(?))',
                [
                    $this->id($session->token()),
                    $session->userId(),
                    (int) $session->mfaPassed(),
                    $data,
                    self::clientIp($request),
                    mb_substr((string) ($request->header('User-Agent') ?? ''), 0, 255),
                    $createdAt->format('Y-m-d H:i:s'),
                    $expires,
                ],
            );
        } else {
            $this->db->execute(
                'UPDATE sessions SET user_id = ?, mfa_passed = ?, data = ?, last_seen_at = UTC_TIMESTAMP(), expires_at = FROM_UNIXTIME(?)
                 WHERE id = ?',
                [$session->userId(), (int) $session->mfaPassed(), $data, $expires, $this->id($session->token())],
            );
        }

        $response->setCookie($this->cookieName(), $session->token(), $this->cookieOptions(0));
    }

    /** Ends every session of a user (password change, disable, MFA reset). */
    public function destroyAllForUser(int $userId, ?Session $except = null): int
    {
        // Signing out everywhere (password change, disable, type change) also
        // forgets devices that could skip the second step.
        $this->db->execute('DELETE FROM mfa_remembered_devices WHERE user_id = ?', [$userId]);
        if ($except !== null) {
            return $this->db->execute('DELETE FROM sessions WHERE user_id = ? AND id <> ?', [$userId, $this->id($except->token())]);
        }

        return $this->db->execute('DELETE FROM sessions WHERE user_id = ?', [$userId]);
    }

    /** Removes expired sessions. Run by cron. */
    public function purge(): int
    {
        return $this->db->execute('DELETE FROM sessions WHERE expires_at <= UTC_TIMESTAMP()');
    }

    public static function clientIp(Request $request): ?string
    {
        $ip = $request->server['REMOTE_ADDR'] ?? null;

        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    private function id(string $token): string
    {
        return $this->crypto->hash($token, 'session');
    }

    /** @return array{expires: int, path: string, secure: bool, httponly: bool, samesite: string} */
    private function cookieOptions(int $expires): array
    {
        return [
            'expires' => $expires,
            'path' => $this->url->basePath() === '' || !$this->https ? '/' : $this->url->basePath() . '/',
            'secure' => $this->https,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }
}
