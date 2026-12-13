<?php

declare(strict_types=1);

namespace Kneppetelt\Users;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Auth\Passwords;
use Kneppetelt\Auth\PasswordTokens;
use Kneppetelt\Core\RateLimiter;
use Kneppetelt\Core\Session;
use Kneppetelt\Core\SessionManager;
use Kneppetelt\Core\Settings;
use Kneppetelt\Core\Url;
use Kneppetelt\Core\UserError;
use Kneppetelt\Mail\Mailer;

/**
 * User management with its rules, emails and audit records. The web UI and
 * the CLI both call this; neither writes to `users` directly.
 *
 * Phase 1 manages admin and staff users. Guest users arrive with sharing (phase 3).
 */
final class UserService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly Passwords $passwords,
        private readonly PasswordTokens $tokens,
        private readonly SessionManager $sessions,
        private readonly Mailer $mailer,
        private readonly RateLimiter $rateLimiter,
        private readonly AuditLog $audit,
        private readonly Settings $settings,
        private readonly Url $url,
    ) {
    }

    /**
     * Creates an admin or staff user. With $password the account is active at
     * once (CLI); otherwise an invitation email asks the user to set one.
     */
    public function create(string $email, string $displayName, string $type, Actor $actor, ?string $password = null, bool $breakGlass = false): User
    {
        $email = UserRepository::normalizeEmail($email);
        $displayName = trim($displayName);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 254) {
            throw new UserError('user.error.email');
        }
        if (!in_array($type, ['admin', 'staff'], true)) {
            throw new UserError('user.error.type');
        }
        if ($displayName === '' || mb_strlen($displayName) > 200) {
            throw new UserError('user.error.name');
        }
        if ($this->users->findByEmail($email) !== null) {
            throw new UserError('user.error.exists');
        }
        if ($password !== null) {
            $this->checkPassword($password, $email, $breakGlass);
        }

        $user = $this->users->insert($email, $displayName, $type, $password === null ? 'invited' : 'active', $breakGlass);
        if ($password !== null) {
            $this->users->update($user->id, ['password_hash' => $this->passwords->hash($password), 'password_changed_at' => gmdate('Y-m-d H:i:s')]);
        }
        $this->audit->record($actor, 'user.create', 'user', $user->uuid, [
            'email' => $email, 'type' => $type, 'invited' => $password === null, 'break_glass' => $breakGlass,
        ]);

        if ($password === null) {
            $this->sendInvite($user, $actor);
        }

        return $this->users->find($user->id) ?? $user;
    }

    /** Changes name and type. The last active admin cannot be demoted. */
    public function update(User $user, string $displayName, string $type, Actor $actor): User
    {
        $displayName = trim($displayName);
        if ($displayName === '' || mb_strlen($displayName) > 200) {
            throw new UserError('user.error.name');
        }
        if (!in_array($type, ['admin', 'staff'], true) || !$user->isCorp()) {
            throw new UserError('user.error.type');
        }
        if ($user->isAdmin() && $type !== 'admin' && $user->isActive() && $this->users->countActiveAdmins() <= 1) {
            throw new UserError('user.error.last_admin');
        }

        $changes = [];
        if ($displayName !== $user->displayName) {
            $changes['display_name'] = $displayName;
        }
        if ($type !== $user->type) {
            $changes['user_type'] = $type;
        }
        if ($changes !== []) {
            $this->users->update($user->id, $changes);
            $this->audit->record($actor, 'user.update', 'user', $user->uuid, [
                'from' => ['display_name' => $user->displayName, 'type' => $user->type],
                'to' => ['display_name' => $displayName, 'type' => $type],
            ]);
            if (isset($changes['user_type'])) {
                // A change of rights takes effect at the next login.
                $this->sessions->destroyAllForUser($user->id);
            }
        }

        return $this->users->find($user->id) ?? $user;
    }

    /** Disables or re-enables a user. Disabling ends their sessions and open links. */
    public function setDisabled(User $user, bool $disabled, Actor $actor): void
    {
        if ($disabled) {
            if ($user->id === $actor->userId) {
                throw new UserError('user.error.disable_self');
            }
            if ($user->isAdmin() && $user->isActive() && $this->users->countActiveAdmins() <= 1) {
                throw new UserError('user.error.last_admin');
            }
            $this->users->update($user->id, ['status' => 'disabled']);
            $this->sessions->destroyAllForUser($user->id);
            $this->tokens->revokeAll($user);
            $this->audit->record($actor, 'user.disable', 'user', $user->uuid);

            return;
        }

        if ($user->status !== 'disabled') {
            return;
        }
        $this->users->update($user->id, [
            'status' => $user->passwordHash === null ? 'invited' : 'active',
            'failed_login_count' => 0,
            'locked_until' => null,
        ]);
        $this->audit->record($actor, 'user.enable', 'user', $user->uuid);
    }

    public function unlock(User $user, Actor $actor): void
    {
        $this->users->update($user->id, ['failed_login_count' => 0, 'locked_until' => null]);
        $this->audit->record($actor, 'user.unlock', 'user', $user->uuid);
    }

    /** Emails a new invitation link (72 hours) to a user who has not set a password yet. */
    public function sendInvite(User $user, Actor $actor): void
    {
        if ($user->status !== 'invited') {
            throw new UserError('user.error.not_invited');
        }
        $token = $this->tokens->create($user, 'invite');
        $this->mailer->queue($user->email, $user->displayName, 'invite', [
            'link' => $this->url->absolute('/password/set/' . $token),
            'hours' => PasswordTokens::TTL_HOURS['invite'],
            'inviter' => $actor->label,
        ]);
        $this->audit->record($actor, 'user.invite_sent', 'user', $user->uuid);
    }

    /**
     * "Forgot password": emails a reset link if the address belongs to an
     * active local account. The caller always shows the same message, so the
     * response does not reveal which addresses have accounts.
     */
    public function requestPasswordReset(string $email, Actor $actor, string $ip): void
    {
        $email = UserRepository::normalizeEmail($email);
        if (!$this->rateLimiter->hit('reset-ip:' . $ip, 10, 3600) || !$this->rateLimiter->hit('reset-email:' . $email, 3, 3600)) {
            $this->audit->record($actor, 'auth.password_reset_rate_limited');

            return;
        }

        $user = $this->users->findByEmail($email);
        if ($user === null || !$user->isActive()) {
            $this->audit->record($actor, 'auth.password_reset_requested', null, null, ['result' => 'no_active_account']);

            return;
        }

        $token = $this->tokens->create($user, 'reset');
        $this->mailer->sendNow($user->email, $user->displayName, 'password_reset', [
            'link' => $this->url->absolute('/password/set/' . $token),
            'minutes' => PasswordTokens::TTL_HOURS['reset'] * 60,
        ]);
        $this->audit->record($actor, 'auth.password_reset_requested', 'user', $user->uuid, ['result' => 'sent']);
    }

    /**
     * Sets a new password: from an invite or reset link, from the account page,
     * or by the CLI. Ends the user's other sessions and confirms by email.
     */
    public function setPassword(User $user, string $password, Actor $actor, ?Session $keepSession = null): void
    {
        $this->checkPassword($password, $user->email, $user->breakGlass);

        $changes = ['password_hash' => $this->passwords->hash($password), 'password_changed_at' => gmdate('Y-m-d H:i:s'),
            'failed_login_count' => 0, 'locked_until' => null];
        if ($user->status === 'invited') {
            $changes['status'] = 'active';
        }
        $this->users->update($user->id, $changes);
        $this->sessions->destroyAllForUser($user->id, $keepSession);
        $this->audit->record($actor, $user->status === 'invited' ? 'user.password_set' : 'user.password_changed', 'user', $user->uuid);

        if ($user->status !== 'invited') {
            $this->mailer->queue($user->email, $user->displayName, 'password_changed', []);
        }
    }

    /** Password change on the account page: needs the current password. */
    public function changeOwnPassword(User $user, string $current, string $new, Actor $actor, Session $session): void
    {
        if (!$this->passwords->verify($current, $user->passwordHash)) {
            $this->audit->record($actor, 'user.password_change_failed', 'user', $user->uuid);
            throw new UserError('account.error.current_password');
        }
        $this->setPassword($user, $new, $actor, $session);
    }

    /** $timezone: an IANA zone such as "Europe/Oslo", or null for the browser's zone. */
    public function updateProfile(User $user, string $displayName, ?string $theme, ?string $timezone, Actor $actor): void
    {
        $displayName = trim($displayName);
        if ($user->isCorp() && ($displayName === '' || mb_strlen($displayName) > 200)) {
            throw new UserError('user.error.name');
        }
        $changes = [];
        if ($displayName !== ($user->displayName ?? '')) {
            $changes['display_name'] = $displayName === '' ? null : $displayName;
        }
        if ($theme !== $user->theme) {
            $changes['theme'] = $theme;
        }
        if ($timezone !== null && !in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new UserError('account.error.timezone');
        }
        if ($timezone !== $user->timezone) {
            $changes['timezone'] = $timezone;
        }
        if ($changes !== []) {
            $this->users->update($user->id, $changes);
            $this->audit->record($actor, 'user.profile_updated', 'user', $user->uuid, ['fields' => array_keys($changes)]);
        }
    }

    /** Throws UserError if $password breaks the policy. */
    public function checkPassword(string $password, string $email, bool $breakGlass = false): void
    {
        $min = max(12, (int) $this->settings->get('auth.password_min_length', 12));
        $problems = (new Passwords($min))->problems($password, $email, $breakGlass);
        if ($problems !== []) {
            throw new UserError($problems[0], ['min' => $breakGlass ? max(20, $min) : $min]);
        }
    }
}
