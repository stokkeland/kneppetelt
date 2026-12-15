<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Admin\SettingsRegistry;
use Kneppetelt\Audit\Actor;
use Kneppetelt\Auth\Authenticator;
use Kneppetelt\Auth\Sso\ProviderService;
use Kneppetelt\Auth\Sso\SsoException;
use Kneppetelt\Auth\Sso\SsoService;
use Kneppetelt\Groups\GroupRepository;
use Kneppetelt\Groups\GroupService;
use Kneppetelt\Mail\Mailer;
use Kneppetelt\Users\UserRepository;
use Kneppetelt\Users\UserService;

/** @phpstan-import-type Provider from ProviderService */
final class SsoTest extends IntegrationTestCase
{
    private const TENANT = '11111111-2222-3333-4444-555555555555';
    private const PASSWORD = 'violet rocket meadow 9';

    /** @var Provider */
    private array $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->services->get(UserService::class)->create('admin@example.com', 'Ada Admin', 'admin', Actor::cli(), self::PASSWORD);
        $this->provider = $this->providers()->save(null, [
            'name' => 'Microsoft', 'tenant_id' => self::TENANT, 'client_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'client_secret' => 'top-secret', 'enabled' => true,
        ], Actor::cli());
    }

    private function providers(): ProviderService
    {
        return $this->app->services->get(ProviderService::class);
    }

    private function sso(): SsoService
    {
        return $this->app->services->get(SsoService::class);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function claims(string $upn, string $oid = '99999999-8888-7777-6666-555555555555', array $extra = []): array
    {
        return $extra + ['tid' => self::TENANT, 'oid' => $oid, 'preferred_username' => $upn, 'name' => 'Kim Example'];
    }

    /** @param array<string, mixed> $extra */
    private function signIn(string $upn, string $oid = '99999999-8888-7777-6666-555555555555', array $extra = []): \Kneppetelt\Users\User
    {
        return $this->sso()->signIn($this->provider, $this->claims($upn, $oid, $extra), $this->request());
    }

    private function expectSso(string $reason, callable $work): void
    {
        try {
            $work();
            $this->fail("Expected {$reason}");
        } catch (SsoException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    public function testSettingsAreStoredEncrypted(): void
    {
        $raw = (string) $this->app->db?->fetchValue('SELECT settings_enc FROM auth_providers');
        $this->assertStringNotContainsString('top-secret', $raw);
        $this->assertSame('top-secret', $this->provider['settings']['client_secret']);

        // An empty secret on update keeps the current one.
        $saved = $this->providers()->save($this->provider, [
            'name' => 'Work account', 'tenant_id' => self::TENANT, 'client_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'client_secret' => '', 'enabled' => true,
        ], Actor::cli());
        $this->assertSame('top-secret', $saved['settings']['client_secret']);
    }

    public function testExistingStaffIsLinkedByUpnThenByObjectId(): void
    {
        $staff = $this->app->services->get(UserService::class)->create('kim@example.com', 'Kim', 'staff', Actor::cli());
        $this->assertSame('invited', $staff->status);

        $user = $this->signIn('Kim@Example.com');
        $this->assertSame($staff->id, $user->id);
        $this->assertSame('active', $user->status, 'signing in through the directory activates an invited account');

        // A renamed UPN still finds the same person through the immutable object id.
        $again = $this->signIn('kim.example@example.com');
        $this->assertSame($staff->id, $again->id);
        $this->assertSame('kim.example@example.com', $this->providers()->identitiesOf($staff->id)[0]['upn']);
    }

    public function testUnknownPeopleNeedARuleAndRulesOnlyCreateStaff(): void
    {
        $this->expectSso('no_account', fn () => $this->signIn('new@example.com'));

        $group = $this->app->services->get(GroupService::class)->create('All staff', '', Actor::cli());
        $this->providers()->addRule($this->provider, 'example.com, example.no', '', [$group['uuid'] => 'member'], 100, Actor::cli());
        // The editable email claim never decides the domain.
        $this->expectSso('no_account', fn () => $this->signIn(
            'outsider@other.org',
            '00000000-0000-0000-0000-000000000001',
            ['email' => 'outsider@example.com'],
        ));

        $user = $this->signIn('new@example.no', '00000000-0000-0000-0000-000000000002', [
            'roles' => ['Admin'], 'wids' => ['62e90394-69f5-4237-9190-012177145e10'],
        ]);
        $this->assertSame('staff', $user->type, 'no claim can make an admin');
        $this->assertSame('active', $user->status);
        $this->assertSame('member', $this->app->services->get(GroupRepository::class)->role($group['id'], $user->id));

        $this->app->services->get(Mailer::class)->processQueue();
        $this->assertStringContainsString('new@example.no', $this->mail->last()->subject);
    }

    public function testRuleWithEntraGroupNeedsTheGroupClaim(): void
    {
        $groupId = 'abcdefab-0000-0000-0000-000000000000';
        $this->providers()->addRule($this->provider, 'example.com', strtoupper($groupId), [], 10, Actor::cli());

        $this->expectSso('no_groups_claim', fn () => $this->signIn('a@example.com', 'a0000000-0000-0000-0000-000000000000'));
        $this->expectSso('no_account', fn () => $this->signIn('a@other.org', 'a0000000-0000-0000-0000-000000000000'));
        $this->expectSso('not_in_group', fn () => $this->signIn('a@example.com', 'a0000000-0000-0000-0000-000000000000', [
            'groups' => ['ffffffff-0000-0000-0000-000000000000'],
        ]));
        $this->expectSso('groups_overage', fn () => $this->signIn('b@example.com', 'b0000000-0000-0000-0000-000000000000', [
            '_claim_names' => ['groups' => 'src1'],
        ]));
        $user = $this->signIn('c@example.com', 'c0000000-0000-0000-0000-000000000000', [
            'groups' => [$groupId],
        ]);
        $this->assertSame('c@example.com', $user->email);

        // A later rule without a group still applies to people the group rule skipped.
        $this->providers()->addRule($this->provider, 'example.com', '', [], 20, Actor::cli());
        $this->assertSame('d@example.com', $this->signIn('d@example.com', 'd0000000-0000-0000-0000-000000000000')->email);
    }

    public function testGuestsDisabledUsersAndOtherTenantsAreRefused(): void
    {
        $users = $this->app->services->get(UserRepository::class);
        $users->insert('guest@example.com', 'Guest', 'guest', 'active');
        $this->expectSso('not_corp', fn () => $this->signIn('guest@example.com'));

        $staff = $this->app->services->get(UserService::class)->create('off@example.com', 'Off', 'staff', Actor::cli(), self::PASSWORD);
        $this->app->services->get(UserService::class)->setDisabled($staff, true, Actor::cli());
        $this->providers()->addRule($this->provider, 'example.com', '', [], 100, Actor::cli());
        $this->expectSso('disabled', fn () => $this->signIn('off@example.com', 'd0000000-0000-0000-0000-000000000000'));
        $this->assertSame('disabled', $users->find($staff->id)?->status, 'stays disabled, is not re-created');

        $otherTenant = ['tid' => '00000000-0000-0000-0000-000000000000'] + $this->claims('x@example.com');
        $this->expectSso('wrong_tenant', fn () => $this->sso()->signIn($this->provider, $otherTenant, $this->request()));
    }

    public function testRulesCanBeEditedAndForgetDeletedGroups(): void
    {
        $groups = $this->app->services->get(GroupService::class);
        $repo = $this->app->services->get(GroupRepository::class);
        $staff = $groups->create('All staff', '', Actor::cli());
        $sales = $groups->create('Sales', '', Actor::cli());
        $rule = $this->providers()->addRule(
            $this->provider,
            'example.com',
            '',
            [$staff['uuid'] => 'member', $sales['uuid'] => 'manager'],
            100,
            Actor::cli(),
        );
        $first = $this->signIn('a@example.com', 'a0000000-0000-0000-0000-000000000000');
        $this->providers()->setRuleEnabled($rule, false, Actor::cli());

        $entra = 'ABCDEFAB-0000-0000-0000-000000000000';
        $this->providers()->updateRule($rule, 'example.com example.no', $entra, [$staff['uuid'] => 'manager', $sales['uuid'] => ''], 5, Actor::cli());
        $edited = $this->providers()->findRule($rule['uuid']) ?? throw new \LogicException();
        $this->assertSame(['example.com', 'example.no'], $edited['domains']);
        $this->assertSame(strtolower($entra), $edited['group_id']);
        $this->assertSame([['group_id' => $staff['id'], 'role' => 'manager']], $edited['default_groups']);
        $this->assertSame(5, $edited['priority']);
        $this->assertFalse($edited['enabled'], 'editing does not turn a rule on');
        $this->assertSame('member', $repo->role($staff['id'], $first->id), 'existing accounts keep their groups');
        try {
            $this->providers()->updateRule($rule, 'not a domain!', '', [], 5, Actor::cli());
            $this->fail('A wrong domain must be refused.');
        } catch (\Kneppetelt\Core\UserError $e) {
            $this->assertSame('sso.error.domain', $e->key);
        }

        $this->assertSame(0, $groups->delete($sales, Actor::cli()));
        $this->assertSame(1, $groups->delete($staff, Actor::cli()));
        $this->assertSame([], $this->providers()->findRule($rule['uuid'])['default_groups'] ?? null);
        $actions = array_column($this->app->db?->fetchAll("SELECT action FROM audit_log WHERE action = 'sso.rule_update'") ?? [], 'action');
        $this->assertCount(1, $actions);
    }

    public function testPasswordFormIsHiddenWhenOnlySingleSignOnIsAllowed(): void
    {
        $registry = $this->app->services->get(SettingsRegistry::class);
        $auth = $this->app->services->get(Authenticator::class);
        $offer = fn (string $ip, bool $sso = true): string => $auth->passwordOffer($this->request($ip), $sso);
        $office = '198.51.100.7';
        $elsewhere = '203.0.113.10';

        $this->assertSame(Authenticator::PASSWORD_FORM, $offer($elsewhere), 'passwords are still allowed for staff');

        $this->assertNull($registry->update('auth.corp.allowed_providers', ['entra'], Actor::cli()));
        $this->assertSame(Authenticator::PASSWORD_LINK, $offer($elsewhere), 'no addresses listed: emergency accounts work anywhere');

        $this->assertNull($registry->update('auth.break_glass.allowed_ips', '198.51.100.0/24', Actor::cli()));
        $this->assertSame(Authenticator::PASSWORD_FORM, $offer($office));
        $this->assertSame(Authenticator::PASSWORD_HIDDEN, $offer($elsewhere));
        $this->assertSame(Authenticator::PASSWORD_FORM, $offer($elsewhere, false), 'no working provider');

        $users = $this->app->services->get(UserRepository::class);
        $guest = $users->insert('guest@other.org', 'Guest', 'guest', 'active');
        $this->assertSame(Authenticator::PASSWORD_LINK, $offer($elsewhere), 'guests only have passwords');
        $users->update($guest->id, ['status' => 'disabled']);
        $this->assertSame(Authenticator::PASSWORD_HIDDEN, $offer($elsewhere));
    }

    public function testPasswordsCanBeLimitedToBreakGlassAccounts(): void
    {
        $service = $this->app->services->get(UserService::class);
        $service->create('staff@example.com', 'Sam', 'staff', Actor::cli(), self::PASSWORD);
        $service->create('glass@example.com', 'Glass', 'admin', Actor::cli(), 'violet rocket meadow lantern 9', true);
        $registry = $this->app->services->get(SettingsRegistry::class);
        $auth = $this->app->services->get(Authenticator::class);

        $this->providers()->save($this->provider, [
            'name' => 'Microsoft', 'tenant_id' => self::TENANT, 'client_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'client_secret' => '', 'enabled' => false,
        ], Actor::cli());
        $this->assertSame('settings.error.need_sso_provider', $registry->update('auth.corp.allowed_providers', ['entra'], Actor::cli()));
        $this->providers()->save($this->provider, [
            'name' => 'Microsoft', 'tenant_id' => self::TENANT, 'client_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'client_secret' => '', 'enabled' => true,
        ], Actor::cli());
        $this->assertNull($registry->update('auth.corp.allowed_providers', ['entra'], Actor::cli()));
        $this->assertFalse($this->sso()->corpMayUse('local'));

        $result = $auth->attemptPassword('staff@example.com', self::PASSWORD, $this->request(), $this->session());
        $this->assertSame(Authenticator::RESULT_SSO_REQUIRED, $result);
        $this->assertSame(
            Authenticator::RESULT_MFA,
            $auth->attemptPassword('glass@example.com', 'violet rocket meadow lantern 9', $this->request(), $this->session()),
        );

        // Break-glass can be limited to known addresses.
        $this->assertSame('settings.error.ip_range', $registry->update('auth.break_glass.allowed_ips', 'office', Actor::cli()));
        $this->assertNull($registry->update('auth.break_glass.allowed_ips', '198.51.100.0/24', Actor::cli()));
        $this->assertSame(
            Authenticator::RESULT_INVALID,
            $auth->attemptPassword('glass@example.com', 'violet rocket meadow lantern 9', $this->request('203.0.113.10'), $this->session()),
        );
        $this->assertSame(
            Authenticator::RESULT_MFA,
            $auth->attemptPassword('glass@example.com', 'violet rocket meadow lantern 9', $this->request('198.51.100.7'), $this->session()),
        );
    }

    public function testCertificatesReplaceTheSecretAndRotateWithoutDowntime(): void
    {
        $in = [
            'name' => 'Microsoft', 'tenant_id' => self::TENANT, 'client_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'client_secret' => '', 'enabled' => true, 'credential' => 'certificate',
        ];
        $provider = $this->providers()->save($this->provider, $in, Actor::cli());
        $this->assertSame('certificate', $provider['settings']['credential']);
        $this->assertSame('', $provider['settings']['client_secret'], 'the old secret is dropped');
        $first = $provider['settings']['cert'];
        $this->assertNotNull($first, 'the first certificate is made when choosing certificates');
        $raw = (string) $this->app->db?->fetchValue('SELECT settings_enc FROM auth_providers');
        $this->assertStringNotContainsString('PRIVATE KEY', $raw, 'stored encrypted');

        // Renewal: the new certificate waits until it is switched on.
        $this->providers()->newCertificate($provider, 'Kneppetelt test', Actor::cli());
        $provider = $this->providers()->find($provider['id']) ?? $provider;
        $this->assertSame($first['sha1'], $provider['settings']['cert']['sha1'] ?? null);
        $next = $provider['settings']['next_cert'];
        $this->assertNotNull($next);

        $this->providers()->activateNextCertificate($provider, Actor::cli());
        $provider = $this->providers()->find($provider['id']) ?? $provider;
        $this->assertNotNull($provider['settings']['cert']);
        $this->assertSame($next['sha1'], $provider['settings']['cert']['sha1']);
        $this->assertNull($provider['settings']['next_cert']);

        // A fresh certificate is not reported as expiring.
        $this->assertSame([], $this->providers()->expiringCertificates(30));
    }
}
