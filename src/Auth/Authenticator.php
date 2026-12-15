<?php

declare(strict_types=1);

namespace Kneppetelt\Auth;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Auth\Sso\SsoService;
use Kneppetelt\Core\IpRange;
use Kneppetelt\Core\RateLimiter;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Session;
use Kneppetelt\Core\SessionManager;
use Kneppetelt\Core\Settings;
use Kneppetelt\Mail\Mailer;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;

/**
 * Local login: password, then second factor. See docs/design.md.
 *
 * Defences: Argon2id, equal timing for unknown accounts, per-IP and
 * per-account rate limits, account lockout with doubling back-off, generic
 * error messages, a new session ID at each privilege change, and an audit
 * record for every outcome.
 */
final class Authenticator
{
    public const RESULT_OK = 'ok';
    public const RESULT_MFA = 'mfa';
    public const RESULT_INVALID = 'invalid';
    public const RESULT_LOCKED = 'locked';
    public const RESULT_RATE_LIMITED = 'rate_limited';
    /** Password correct, but admin and staff must sign in with the business's identity provider. */
    public const RESULT_SSO_REQUIRED = 'sso_required';

    /** How the sign-in page offers passwords: see passwordOffer(). */
    public const PASSWORD_FORM = 'form';
    public const PASSWORD_LINK = 'link';
    public const PASSWORD_HIDDEN = 'hidden';

    /** Session key holding the user id between the password step and the MFA step. */
    public const PENDING_KEY = 'login_pending';

    /** Minutes a password-verified login may wait for its second factor. */
    public const PENDING_MINUTES = 10;

    public function __construct(
        private readonly UserRepository $users,
        private readonly Passwords $passwords,
        private readonly MfaService $mfa,
        private readonly RateLimiter $rateLimiter,
        private readonly Settings $settings,
        private readonly AuditLog $audit,
        private readonly Mailer $mailer,
    ) {
    }

    /**
     * How the sign-in page should offer passwords to this visitor, once single
     * sign-on works ($ssoAvailable) and is required for admins and staff:
     * - the form, from an address listed for break-glass accounts;
     * - a link to the form, when guests have accounts (they only have passwords) or
     *   no break-glass addresses are listed (an outage must not lock everyone out);
     * - otherwise nothing, because nobody could use a password from here.
     */
    public function passwordOffer(Request $request, bool $ssoAvailable): string
    {
        if (!$ssoAvailable || $this->localAllowed()) {
            return self::PASSWORD_FORM;
        }
        $listed = trim((string) $this->settings->get('auth.break_glass.allowed_ips', '')) !== '';
        if ($listed && $this->breakGlassIpAllowed(SessionManager::clientIp($request) ?? 'unknown')) {
            return self::PASSWORD_FORM;
        }

        return !$listed || $this->users->countByType()['guest'] > 0 ? self::PASSWORD_LINK : self::PASSWORD_HIDDEN;
    }

    /**
     * Step 1: checks email and password. On success the session either becomes
     * logged in (RESULT_OK) or waits for the second factor (RESULT_MFA).
     *
     * $deviceToken is the browser's "remembered device" cookie: if it belongs to
     * this user and is still valid, the second step is skipped.
     */
    public function attemptPassword(string $email, string $password, Request $request, Session $session, ?string $deviceToken = null): string
    {
        $email = UserRepository::normalizeEmail($email);
        $ip = SessionManager::clientIp($request) ?? 'unknown';

        // Per-IP and per-address limits apply whether or not the account exists.
        if (!$this->rateLimiter->hit('login-ip:' . $ip, 30, 900) || !$this->rateLimiter->hit('login-email:' . $email, 15, 900)) {
            $this->audit->record(Actor::anonymous($request, $email), 'auth.login_rate_limited');

            return self::RESULT_RATE_LIMITED;
        }

        $user = $email === '' ? null : $this->users->findByEmail($email);
        $valid = $this->passwords->verify($password, $user?->passwordHash);

        if ($user === null) {
            $this->audit->record(Actor::anonymous($request, $email), 'auth.login_failed', null, null, ['reason' => 'unknown_account']);

            return self::RESULT_INVALID;
        }
        if ($user->isLocked()) {
            $this->audit->record(Actor::anonymous($request, $email), 'auth.login_failed', 'user', $user->uuid, ['reason' => 'locked']);

            return self::RESULT_LOCKED;
        }
        if (!$valid) {
            $this->recordFailure($user, $request, 'wrong_password');

            return $this->users->find($user->id)?->isLocked() ? self::RESULT_LOCKED : self::RESULT_INVALID;
        }
        if (!$user->isActive()) {
            $this->audit->record(Actor::anonymous($request, $email), 'auth.login_failed', 'user', $user->uuid, [
                'reason' => 'status_' . $user->status,
            ]);

            return self::RESULT_INVALID;
        }

        // When admins have required single sign-on, only break-glass accounts may use a password.
        if ($user->isCorp() && !$user->breakGlass && !$this->localAllowed()) {
            $this->audit->record(Actor::anonymous($request, $email), 'auth.login_failed', 'user', $user->uuid, ['reason' => 'local_not_allowed']);

            return self::RESULT_SSO_REQUIRED;
        }
        if ($user->breakGlass && !$this->breakGlassIpAllowed($ip)) {
            $this->audit->record(Actor::anonymous($request, $email), 'auth.login_failed', 'user', $user->uuid, ['reason' => 'break_glass_ip']);

            return self::RESULT_INVALID;
        }

        $this->users->update($user->id, ['failed_login_count' => 0, 'locked_until' => null]);
        if ($user->passwordHash !== null && $this->passwords->needsRehash($user->passwordHash)) {
            $this->users->update($user->id, ['password_hash' => $this->passwords->hash($password)]);
        }

        if ($this->mfa->isRequired($user) && $this->mfa->isRememberedDevice($user, $deviceToken)) {
            $this->complete($user, $session, $request, 'password_remembered_device');

            return self::RESULT_OK;
        }
        if ($this->mfa->isRequired($user)) {
            // Not logged in yet: the session only remembers who passed step 1.
            $session->login($user->id, false);
            $session->set(self::PENDING_KEY, ['user' => $user->id, 'at' => time()]);
            $this->audit->record(Actor::user($user, $request), 'auth.password_ok', 'user', $user->uuid);

            return self::RESULT_MFA;
        }

        $this->complete($user, $session, $request, 'password');

        return self::RESULT_OK;
    }

    /** The user waiting for their second factor in this session, if any. */
    public function pendingUser(Session $session): ?User
    {
        $pending = $session->get(self::PENDING_KEY);
        if (!is_array($pending) || !isset($pending['user'], $pending['at']) || $session->userId() !== $pending['user']) {
            return null;
        }
        if (time() - (int) $pending['at'] > self::PENDING_MINUTES * 60) {
            $session->remove(self::PENDING_KEY);

            return null;
        }
        $user = $this->users->find((int) $pending['user']);

        return $user !== null && $user->isActive() && !$user->isLocked() ? $user : null;
    }

    /**
     * Step 2: checks a second-factor code. $method is totp, email or recovery.
     * Wrong codes count toward the same lockout as wrong passwords.
     */
    public function attemptSecondFactor(User $user, string $method, string $code, Request $request, Session $session): string
    {
        if (!$this->rateLimiter->hit('mfa-verify:' . $user->id, 10, 900)) {
            $this->audit->record(Actor::user($user, $request), 'auth.mfa_rate_limited', 'user', $user->uuid);

            return self::RESULT_RATE_LIMITED;
        }

        // Check the method is allowed for this user before testing (and possibly
        // using up) a code, e.g. email codes are refused for break-glass accounts.
        $ok = in_array($method, $this->mfa->methods($user), true) && match ($method) {
            'totp' => $this->mfa->verifyTotp($user, $code),
            'email' => $this->mfa->verifyEmailCode($user, $code),
            'recovery' => $this->mfa->verifyRecoveryCode($user, $code),
            default => false,
        };
        if (!$ok) {
            $this->recordFailure($user, $request, 'wrong_' . $method . '_code');

            return $this->users->find($user->id)?->isLocked() ? self::RESULT_LOCKED : self::RESULT_INVALID;
        }

        $this->users->update($user->id, ['failed_login_count' => 0, 'locked_until' => null]);
        $this->complete($user, $session, $request, $method);
        if ($method === 'recovery') {
            $this->audit->record(Actor::user($user, $request), 'auth.mfa.recovery_code_used', 'user', $user->uuid, [
                'remaining' => $this->mfa->recoveryCodesLeft($user),
            ]);
        }

        return self::RESULT_OK;
    }

    public function logout(?User $user, Session $session, Request $request): void
    {
        if ($user !== null) {
            $this->audit->record(Actor::user($user, $request), 'auth.logout', 'user', $user->uuid);
        }
        $session->logout();
    }

    private function complete(User $user, Session $session, Request $request, string $method): void
    {
        $session->remove(self::PENDING_KEY);
        $session->login($user->id, true);
        $this->users->update($user->id, ['last_login_at' => gmdate('Y-m-d H:i:s')]);
        $this->audit->record(Actor::user($user, $request), 'auth.login', 'user', $user->uuid, ['method' => $method]);
        if ($user->breakGlass) {
            $this->announceBreakGlass($user, $request);
        }
    }

    /** Whether admins and staff may sign in with a password (setting auth.corp.allowed_providers). */
    private function localAllowed(): bool
    {
        return in_array('local', SsoService::allowedProviders($this->settings->get('auth.corp.allowed_providers')), true);
    }

    /** Break-glass accounts may be limited to listed address ranges (setting auth.break_glass.allowed_ips). */
    private function breakGlassIpAllowed(string $ip): bool
    {
        try {
            $ranges = IpRange::parseList((string) $this->settings->get('auth.break_glass.allowed_ips', ''));
        } catch (\Kneppetelt\Core\UserError) {
            return false;
        }

        return $ranges === [] || IpRange::matchesAny($ip, $ranges);
    }

    /** Every break-glass sign-in is audited and emailed to all active admins. */
    private function announceBreakGlass(User $user, Request $request): void
    {
        $ip = SessionManager::clientIp($request) ?? 'unknown';
        $this->audit->record(Actor::user($user, $request), 'auth.break_glass_login', 'user', $user->uuid, ['ip' => $ip]);
        foreach ($this->users->search(['type' => 'admin', 'status' => 'active'], 50)['users'] as $admin) {
            $this->mailer->queue($admin->email, $admin->displayName, 'break_glass_login', [
                'name' => (string) $user->displayName,
                'email' => $user->email,
                'ip' => $ip,
                'time' => gmdate('Y-m-d H:i') . ' UTC',
            ]);
        }
    }

    private function recordFailure(User $user, Request $request, string $reason): void
    {
        $count = $this->users->recordFailedLogin($user->id);
        $threshold = max(3, (int) $this->settings->get('auth.lockout_threshold', 5));
        $details = ['reason' => $reason, 'failures' => $count];

        if ($count >= $threshold && $count % $threshold === 0) {
            // 15 min, then 30, 60... doubling with each further round of failures, capped at 24 h.
            $minutes = (int) min(1440, max(1, (int) $this->settings->get('auth.lockout_minutes', 15)) * 2 ** (intdiv($count, $threshold) - 1));
            $this->users->update($user->id, ['locked_until' => gmdate('Y-m-d H:i:s', time() + $minutes * 60)]);
            $details['locked_minutes'] = $minutes;
        }

        $this->audit->record(Actor::anonymous($request, $user->email), 'auth.login_failed', 'user', $user->uuid, $details);
    }
}
