<?php

declare(strict_types=1);

namespace Kneppetelt\Auth\Sso;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Session;
use Kneppetelt\Core\Settings;
use Kneppetelt\Core\Url;
use Kneppetelt\Groups\GroupRepository;
use Kneppetelt\Mail\Mailer;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;

/**
 * Sign-in through an identity provider, and what happens after it: find the
 * linked user, link by email, or create a staff account from a provisioning
 * rule. See the flow chart in docs/design.md.
 *
 * Safeguards: the tenant is checked on every token; domains are matched on
 * the UPN, never the editable email claim; rules only ever create staff, and
 * admin rights are only given by hand; disabled users stay disabled; guests
 * never sign in this way.
 *
 * @phpstan-import-type Provider from ProviderService
 */
final class SsoService
{
    /** Session key for the state of a sign-in in progress. */
    private const SESSION_KEY = 'sso_pending';

    /** Minutes a sign-in may take at the provider. */
    private const PENDING_MINUTES = 10;

    public function __construct(
        private readonly Database $db,
        private readonly ProviderService $providers,
        private readonly EntraClient $entra,
        private readonly UserRepository $users,
        private readonly GroupRepository $groups,
        private readonly Mailer $mailer,
        private readonly AuditLog $audit,
        private readonly Settings $settings,
        private readonly Url $url,
    ) {
    }

    /** May admin and staff users sign in with this method ("local" or "entra")? */
    public function corpMayUse(string $method): bool
    {
        return in_array($method, self::allowedProviders($this->settings->get('auth.corp.allowed_providers', ['local', 'entra'])), true);
    }

    /** @return list<string> */
    public static function allowedProviders(mixed $value): array
    {
        $list = array_values(array_filter(is_array($value) ? $value : [], 'is_string'));

        return $list === [] ? ['local', 'entra'] : $list;
    }

    public function redirectUri(): string
    {
        return $this->url->absolute('/login/sso/callback');
    }

    /**
     * Starts a sign-in: remembers state, nonce and PKCE verifier in the session
     * and returns the provider URL to send the browser to.
     *
     * @param Provider $provider
     */
    public function begin(array $provider, Session $session): string
    {
        $pending = [
            'provider' => $provider['uuid'],
            'state' => Crypto::token(),
            'nonce' => Crypto::token(),
            'verifier' => Crypto::token(48),
            'at' => time(),
        ];
        $session->set(self::SESSION_KEY, $pending);

        return $this->entra->authorizeUrl($provider['settings'], $this->redirectUri(), $pending['state'], $pending['nonce'], $pending['verifier']);
    }

    /**
     * Finishes a sign-in from the provider's redirect. Returns the signed-in
     * user; throws SsoException (already audited) on any failure.
     *
     * @param array<string, string> $query the callback's query parameters
     */
    public function finish(array $query, Session $session, Request $request): User
    {
        $pending = $session->get(self::SESSION_KEY);
        $session->remove(self::SESSION_KEY);

        try {
            if (!is_array($pending) || !isset($pending['provider'], $pending['state'], $pending['nonce'], $pending['verifier'], $pending['at'])) {
                throw new SsoException('no_pending_sign_in');
            }
            if (time() - (int) $pending['at'] > self::PENDING_MINUTES * 60) {
                throw new SsoException('expired');
            }
            if (!hash_equals((string) $pending['state'], $query['state'] ?? '')) {
                throw new SsoException('wrong_state');
            }
            if (isset($query['error'])) {
                throw new SsoException('provider_error', ['error' => substr($query['error'], 0, 100)]);
            }
            $provider = $this->providers->findByUuid((string) $pending['provider']);
            if ($provider === null || !$provider['enabled']) {
                throw new SsoException('provider_disabled');
            }
            if (!$this->corpMayUse($provider['type'])) {
                throw new SsoException('method_not_allowed');
            }
            $claims = $this->entra->redeem(
                $provider['settings'],
                $query['code'] ?? '',
                $this->redirectUri(),
                (string) $pending['verifier'],
                (string) $pending['nonce'],
            );
        } catch (SsoException $e) {
            $this->audit->record(Actor::anonymous($request), 'auth.sso_failed', null, null, ['reason' => $e->reason] + $e->details);
            throw $e;
        }

        $user = $this->signIn($provider, $claims, $request);
        $session->login($user->id, true);
        $this->users->update($user->id, ['last_login_at' => gmdate('Y-m-d H:i:s')]);
        $this->audit->record(Actor::user($user, $request), 'auth.login', 'user', $user->uuid, [
            'method' => $provider['type'], 'provider' => $provider['name'],
        ]);

        return $user;
    }

    /**
     * Maps validated ID-token claims to a user: linked identity, then email
     * match, then provisioning rules. Public for tests.
     *
     * @param Provider $provider
     * @param array<string, mixed> $claims
     */
    public function signIn(array $provider, array $claims, Request $request): User
    {
        $tid = strtolower((string) ($claims['tid'] ?? ''));
        $oid = strtolower((string) ($claims['oid'] ?? ''));
        $subject = $tid . ':' . $oid;
        // The UPN identifies the account in the tenant; "email" can be edited by users in some tenants.
        $upn = UserRepository::normalizeEmail((string) ($claims['upn'] ?? $claims['preferred_username'] ?? ''));
        $email = UserRepository::normalizeEmail((string) ($claims['email'] ?? ''));
        $label = $upn !== '' ? $upn : $email;

        try {
            if ($tid !== $provider['settings']['tenant_id'] || $oid === '') {
                throw new SsoException('wrong_tenant');
            }

            $identity = $this->db->fetchOne('SELECT * FROM user_identities WHERE provider_id = ? AND subject = ?', [$provider['id'], $subject]);
            $user = $identity === null ? null : $this->users->find((int) $identity['user_id']);
            $how = 'linked';
            if ($user === null) {
                $user = $this->matchByEmail($upn, $email);
                $how = 'matched';
            }
            if ($user === null) {
                $user = $this->provision($provider, $claims, $upn, $request);
                $how = 'created';
            }
            if ($user === null) {
                throw new SsoException('no_account');
            }
            if (!$user->isCorp()) {
                throw new SsoException('not_corp');
            }
            if ($user->status === 'disabled') {
                throw new SsoException('disabled');
            }
            if ($user->isLocked()) {
                throw new SsoException('locked');
            }
        } catch (SsoException $e) {
            $this->audit->record(Actor::anonymous($request, $label), 'auth.sso_failed', null, null, [
                'reason' => $e->reason, 'provider' => $provider['name'], 'upn' => $upn,
            ] + $e->details);
            throw $e;
        }

        if ($user->status === 'invited') {
            // Signing in through the business's directory proves the address: no password needed.
            $this->users->update($user->id, ['status' => 'active']);
        }
        if ($identity === null) {
            $this->db->execute(
                'INSERT INTO user_identities (user_id, provider_id, subject, upn, external_email, last_login_at, created_at)
                 VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                [$user->id, $provider['id'], $subject, $upn === '' ? null : $upn, $email === '' ? null : $email],
            );
            $this->audit->record(Actor::user($user, $request), 'sso.identity_link', 'user', $user->uuid, [
                'provider' => $provider['name'], 'upn' => $upn, 'how' => $how,
            ]);
        } else {
            // UPN and email may change in Entra; the link stays on the immutable object id.
            $this->db->execute(
                'UPDATE user_identities SET upn = ?, external_email = ?, last_login_at = UTC_TIMESTAMP() WHERE id = ?',
                [$upn === '' ? null : $upn, $email === '' ? null : $email, $identity['id']],
            );
        }

        return $this->users->find($user->id) ?? $user;
    }

    /** An existing admin or staff account with this UPN, or else this email. */
    private function matchByEmail(string $upn, string $email): ?User
    {
        foreach (array_unique(array_filter([$upn, $email])) as $address) {
            $user = $this->users->findByEmail($address);
            if ($user !== null) {
                // Guests are outside the business: an Entra account never takes one over.
                return $user->isCorp() ? $user : throw new SsoException('not_corp');
            }
        }

        return null;
    }

    /**
     * Creates a staff account when a rule matches the UPN's domain (and the
     * Entra group, if the rule names one). Admins are told by email. When only
     * the group requirement stood in the way, the exception says so, so that the
     * audit log shows what to fix.
     *
     * @param Provider $provider
     * @param array<string, mixed> $claims
     */
    private function provision(array $provider, array $claims, string $upn, Request $request): ?User
    {
        $at = strrpos($upn, '@');
        if ($at === false || filter_var($upn, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $domain = substr($upn, $at + 1);
        $groups = $claims['groups'] ?? null;
        $overage = isset($claims['_claim_names']) && is_array($claims['_claim_names']) && isset($claims['_claim_names']['groups']);
        $missedGroup = null;

        foreach ($this->providers->rules($provider['id']) as $rule) {
            if (!$rule['enabled'] || !in_array($domain, $rule['domains'], true)) {
                continue;
            }
            if ($rule['group_id'] !== null) {
                if ($overage) {
                    // Too many groups to fit in the token: Entra leaves them out. See docs/entra-id-setup.md.
                    throw new SsoException('groups_overage');
                }
                $ids = array_map(static fn ($g): string => strtolower((string) $g), is_array($groups) ? $groups : []);
                if (!in_array($rule['group_id'], $ids, true)) {
                    $missedGroup ??= $rule['group_id'];
                    continue;
                }
            }

            $name = trim((string) ($claims['name'] ?? ''));
            $user = $this->users->insert($upn, $name === '' ? $upn : mb_substr($name, 0, 200), 'staff', 'active');
            $added = [];
            foreach ($rule['default_groups'] as $membership) {
                $group = $this->groups->find($membership['group_id']);
                if ($group !== null) {
                    $this->groups->setMember($group['id'], $user->id, $membership['role']);
                    $added[] = $group['name'] . ':' . $membership['role'];
                }
            }
            $this->audit->record(Actor::anonymous($request, $upn), 'user.create', 'user', $user->uuid, [
                'email' => $upn, 'type' => 'staff', 'provisioned_by' => $provider['name'], 'rule' => $rule['uuid'], 'groups' => $added,
            ]);
            $this->notifyAdmins($user, $provider['name'], $added);

            return $user;
        }

        if ($missedGroup !== null) {
            // No claim at all usually means the app registration does not send groups.
            throw is_array($groups)
                ? new SsoException('not_in_group', ['entra_group' => $missedGroup, 'groups_in_token' => count($groups)])
                : new SsoException('no_groups_claim', ['entra_group' => $missedGroup]);
        }

        return null;
    }

    /**
     * Emails the admins when a sign-in certificate is about to expire: 30, 14, 7,
     * 3 and 1 day(s) before, and daily once expired. Run by cron daily.
     */
    public function warnExpiringCertificates(): int
    {
        $sent = 0;
        foreach ($this->providers->expiringCertificates(30) as $cert) {
            if (!in_array($cert['days'], [30, 14, 7, 3, 1], true) && $cert['days'] > 0) {
                continue;
            }
            foreach ($this->users->search(['type' => 'admin', 'status' => 'active'], 50)['users'] as $admin) {
                $this->mailer->queue($admin->email, $admin->displayName, 'sso_certificate_expiring', [
                    'provider' => $cert['provider'],
                    'thumbprint' => $cert['thumbprint'],
                    'expires' => $cert['expires'] . ' UTC',
                    'days' => max(0, $cert['days']),
                ]);
                $sent++;
            }
        }

        return $sent;
    }

    /** @param list<string> $groups */
    private function notifyAdmins(User $user, string $provider, array $groups): void
    {
        $admins = $this->users->search(['type' => 'admin', 'status' => 'active'], 50)['users'];
        foreach ($admins as $admin) {
            $this->mailer->queue($admin->email, $admin->displayName, 'sso_user_created', [
                'name' => (string) $user->displayName,
                'email' => $user->email,
                'provider' => $provider,
                'groups' => implode(', ', $groups),
                'link' => $this->url->absolute('/admin/users/' . $user->uuid),
            ]);
        }
    }
}
