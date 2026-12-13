<?php

declare(strict_types=1);

namespace Kneppetelt\Auth;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\RateLimiter;
use Kneppetelt\Core\Settings;
use Kneppetelt\Core\UserError;
use Kneppetelt\Mail\Mailer;
use Kneppetelt\Users\User;

/**
 * Second factors for local accounts: authenticator app (TOTP), emailed code,
 * and one-time recovery codes. See docs/plan/04-auth-and-access.md ("MFA").
 *
 * Email codes need no enrollment. Break-glass accounts may not use them: a
 * mailbox may be down (or compromised) exactly when break-glass is needed.
 */
final class MfaService
{
    public const EMAIL_CODE_MINUTES = 10;
    public const EMAIL_CODE_MAX_ATTEMPTS = 5;
    public const EMAIL_CODES_PER_15_MIN = 5;
    public const RECOVERY_CODE_COUNT = 10;

    public function __construct(
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Settings $settings,
        private readonly Mailer $mailer,
        private readonly RateLimiter $rateLimiter,
        private readonly AuditLog $audit,
    ) {
    }

    /** Whether $user must pass a second factor at login. */
    public function isRequired(User $user): bool
    {
        if ($user->isCorp() || $user->breakGlass) {
            return true; // Not configurable for corp users (plan 04).
        }

        return $user->mfaRequired ?? (bool) $this->settings->get('mfa.guest.required', true);
    }

    /**
     * Methods $user can use right now, in order of preference.
     *
     * @return list<string> subset of totp, email, recovery
     */
    public function methods(User $user): array
    {
        $methods = [];
        if ($this->hasTotp($user)) {
            $methods[] = 'totp';
        }
        if (!$user->breakGlass) {
            $methods[] = 'email';
        }
        if ($this->recoveryCodesLeft($user) > 0) {
            $methods[] = 'recovery';
        }

        return $methods;
    }

    // --- Email codes -------------------------------------------------------

    /** Emails a new login code. Older unused codes stop working. */
    public function sendEmailCode(User $user, Actor $actor): void
    {
        if ($user->breakGlass) {
            throw new UserError('mfa.error.email_not_allowed');
        }
        if (!$this->rateLimiter->hit('mfa-email:' . $user->id, self::EMAIL_CODES_PER_15_MIN, 900)) {
            throw new UserError('mfa.error.too_many_codes');
        }

        $code = Crypto::numericCode(6);
        $this->db->execute('UPDATE mfa_email_codes SET consumed_at = UTC_TIMESTAMP() WHERE user_id = ? AND consumed_at IS NULL', [$user->id]);
        $this->db->execute(
            'INSERT INTO mfa_email_codes (user_id, code_hash, expires_at, created_at)
             VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL ? MINUTE, UTC_TIMESTAMP())',
            [$user->id, $this->crypto->hash($code, 'mfa-email:' . $user->id), self::EMAIL_CODE_MINUTES],
        );

        $this->mailer->sendNow($user->email, $user->displayName, 'login_code', [
            'code' => $code,
            'minutes' => self::EMAIL_CODE_MINUTES,
        ]);
        $this->audit->record($actor, 'auth.mfa.email_code_sent', 'user', $user->uuid);
    }

    public function verifyEmailCode(User $user, string $code): bool
    {
        if ($user->breakGlass) {
            return false;
        }
        $code = preg_replace('/\D/', '', $code) ?? '';
        $row = $this->db->fetchOne(
            'SELECT id, code_hash, attempts FROM mfa_email_codes
             WHERE user_id = ? AND consumed_at IS NULL AND expires_at > UTC_TIMESTAMP()
             ORDER BY id DESC LIMIT 1',
            [$user->id],
        );
        if ($row === null || (int) $row['attempts'] >= self::EMAIL_CODE_MAX_ATTEMPTS) {
            return false;
        }

        $this->db->execute('UPDATE mfa_email_codes SET attempts = attempts + 1 WHERE id = ?', [$row['id']]);
        if (!hash_equals((string) $row['code_hash'], $this->crypto->hash($code, 'mfa-email:' . $user->id))) {
            return false;
        }

        // Single use: only the request that flips consumed_at wins.
        return $this->db->execute(
            'UPDATE mfa_email_codes SET consumed_at = UTC_TIMESTAMP() WHERE id = ? AND consumed_at IS NULL',
            [$row['id']],
        ) === 1;
    }

    // --- Authenticator app (TOTP) -----------------------------------------

    public function hasTotp(User $user): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM mfa_totp WHERE user_id = ? AND confirmed_at IS NOT NULL', [$user->id]) !== null;
    }

    /**
     * Encrypts a not-yet-confirmed secret for keeping in the session during
     * enrollment. An already confirmed authenticator stays active until the
     * new one is confirmed.
     */
    public function sealPendingSecret(User $user, string $secret): string
    {
        return $this->crypto->encrypt($secret, 'totp-pending:' . $user->id);
    }

    public function openPendingSecret(User $user, string $sealed): ?string
    {
        try {
            return $this->crypto->decrypt($sealed, 'totp-pending:' . $user->id);
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * Confirms enrollment with a first code from the app. On success the secret
     * is stored as the user's authenticator and new recovery codes are returned
     * (show them once).
     *
     * @return list<string>|null recovery codes, or null if the code was wrong
     */
    public function confirmTotp(User $user, string $secret, string $code, Actor $actor): ?array
    {
        $step = Totp::verify($secret, $code);
        if ($step === null) {
            return null;
        }

        $this->db->execute('DELETE FROM mfa_totp WHERE user_id = ?', [$user->id]);
        $this->db->execute(
            'INSERT INTO mfa_totp (user_id, secret_enc, confirmed_at, last_used_step, created_at, updated_at)
             VALUES (?, ?, UTC_TIMESTAMP(), ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [$user->id, $this->crypto->encrypt($secret, 'totp:' . $user->id), $step],
        );
        $this->audit->record($actor, 'auth.mfa.totp_enrolled', 'user', $user->uuid);

        return $this->generateRecoveryCodes($user, $actor);
    }

    public function verifyTotp(User $user, string $code): bool
    {
        $row = $this->db->fetchOne(
            'SELECT id, secret_enc, last_used_step FROM mfa_totp WHERE user_id = ? AND confirmed_at IS NOT NULL',
            [$user->id],
        );
        if ($row === null) {
            return false;
        }

        $secret = $this->crypto->decrypt((string) $row['secret_enc'], 'totp:' . $user->id);
        $last = $row['last_used_step'] === null ? null : (int) $row['last_used_step'];
        $step = Totp::verify($secret, $code, $last);
        if ($step === null) {
            return false;
        }

        // Record the step atomically, so two simultaneous logins cannot both use one code.
        return $this->db->execute(
            'UPDATE mfa_totp SET last_used_step = ?, updated_at = UTC_TIMESTAMP()
             WHERE id = ? AND (last_used_step IS NULL OR last_used_step < ?)',
            [$step, $row['id'], $step],
        ) === 1;
    }

    public function removeTotp(User $user, Actor $actor): void
    {
        if ($user->breakGlass) {
            throw new UserError('mfa.error.break_glass_needs_totp');
        }
        $this->db->execute('DELETE FROM mfa_totp WHERE user_id = ?', [$user->id]);
        $this->db->execute('DELETE FROM mfa_recovery_codes WHERE user_id = ?', [$user->id]);
        $this->audit->record($actor, 'auth.mfa.totp_removed', 'user', $user->uuid);
    }

    // --- Recovery codes -----------------------------------------------------

    /** @return list<string> the new codes (shown once); old codes stop working */
    public function generateRecoveryCodes(User $user, Actor $actor): array
    {
        $this->db->execute('DELETE FROM mfa_recovery_codes WHERE user_id = ?', [$user->id]);
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $raw = strtolower(Totp::base32Encode(random_bytes(7))); // 12 chars, 56 bits
            $code = substr($raw, 0, 5) . '-' . substr($raw, 5, 5);
            $codes[] = $code;
            $this->db->execute(
                'INSERT INTO mfa_recovery_codes (user_id, code_hash, created_at) VALUES (?, ?, UTC_TIMESTAMP())',
                [$user->id, $this->crypto->hash(self::normalizeRecovery($code), 'recovery:' . $user->id)],
            );
        }
        $this->audit->record($actor, 'auth.mfa.recovery_codes_generated', 'user', $user->uuid);

        return $codes;
    }

    public function verifyRecoveryCode(User $user, string $code): bool
    {
        return $this->db->execute(
            'UPDATE mfa_recovery_codes SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND code_hash = ? AND used_at IS NULL',
            [$user->id, $this->crypto->hash(self::normalizeRecovery($code), 'recovery:' . $user->id)],
        ) === 1;
    }

    public function recoveryCodesLeft(User $user): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM mfa_recovery_codes WHERE user_id = ? AND used_at IS NULL', [$user->id]);
    }

    // --- Admin --------------------------------------------------------------

    /** Removes every second factor of $user (admin action, e.g. lost phone). */
    public function reset(User $user, Actor $actor): void
    {
        $this->db->execute('DELETE FROM mfa_totp WHERE user_id = ?', [$user->id]);
        $this->db->execute('DELETE FROM mfa_recovery_codes WHERE user_id = ?', [$user->id]);
        $this->db->execute('DELETE FROM mfa_email_codes WHERE user_id = ?', [$user->id]);
        $this->db->execute('DELETE FROM mfa_remembered_devices WHERE user_id = ?', [$user->id]);
        $this->audit->record($actor, 'user.mfa_reset', 'user', $user->uuid);
        $this->mailer->queue($user->email, $user->displayName, 'mfa_reset', ['by' => $actor->label ?? 'an administrator']);
    }

    // --- Remembered devices -----------------------------------------------------

    /** Days a device may skip the second step after "remember this device"; 0 when the feature is off. */
    public function rememberDays(User $user): int
    {
        if ($user->breakGlass) {
            // Emergency accounts always confirm with their authenticator app.
            return 0;
        }

        return max(0, min(365, (int) $this->settings->get('auth.mfa_remember_days', 30)));
    }

    /**
     * Remembers this browser for $user and returns the token to put in its cookie.
     * Only a keyed hash of the token is stored.
     */
    public function rememberDevice(User $user, ?string $userAgent, ?string $ip, Actor $actor): ?string
    {
        $days = $this->rememberDays($user);
        if ($days === 0) {
            return null;
        }
        $token = Crypto::token();
        $this->db->execute(
            'INSERT INTO mfa_remembered_devices (user_id, token_hash, user_agent, ip, created_at, expires_at)
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ? DAY)',
            [$user->id, $this->crypto->hash($token, 'mfa-device'), $userAgent === null ? null : mb_substr($userAgent, 0, 255), $ip, $days],
        );
        $this->audit->record($actor, 'auth.mfa.device_remembered', 'user', $user->uuid, ['days' => $days]);

        return $token;
    }

    /**
     * Is $token a remembered device of $user, still valid? The expiry is fixed when
     * the device is remembered; lowering the setting also shortens existing devices.
     */
    public function isRememberedDevice(User $user, ?string $token): bool
    {
        $days = $this->rememberDays($user);
        if ($token === null || $token === '' || $days === 0 || strlen($token) > 100) {
            return false;
        }
        $row = $this->db->fetchOne(
            'SELECT id FROM mfa_remembered_devices WHERE token_hash = ? AND user_id = ?
                AND expires_at > UTC_TIMESTAMP() AND created_at > UTC_TIMESTAMP() - INTERVAL ? DAY',
            [$this->crypto->hash($token, 'mfa-device'), $user->id, $days],
        );
        if ($row === null) {
            return false;
        }
        $this->db->execute('UPDATE mfa_remembered_devices SET last_used_at = UTC_TIMESTAMP() WHERE id = ?', [$row['id']]);

        return true;
    }

    public function rememberedDeviceCount(User $user): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM mfa_remembered_devices WHERE user_id = ? AND expires_at > UTC_TIMESTAMP()',
            [$user->id],
        );
    }

    /** Forgets every remembered device of $user: the next sign-in asks for a code everywhere. */
    public function forgetDevices(User $user, ?Actor $actor = null): int
    {
        $count = $this->db->execute('DELETE FROM mfa_remembered_devices WHERE user_id = ?', [$user->id]);
        if ($actor !== null && $count > 0) {
            $this->audit->record($actor, 'auth.mfa.devices_forgotten', 'user', $user->uuid, ['count' => $count]);
        }

        return $count;
    }

    /** Removes expired and used email codes. Run by cron. */
    public function purge(): int
    {
        $this->db->execute('DELETE FROM mfa_remembered_devices WHERE expires_at < UTC_TIMESTAMP()');

        return $this->db->execute(
            'DELETE FROM mfa_email_codes WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 1 DAY OR consumed_at < UTC_TIMESTAMP() - INTERVAL 1 DAY',
        );
    }

    private static function normalizeRecovery(string $code): string
    {
        return strtolower(preg_replace('/[^a-z2-7]/i', '', $code) ?? '');
    }
}
