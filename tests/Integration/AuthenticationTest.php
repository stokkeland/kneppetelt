<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Auth\Authenticator;
use Kneppetelt\Auth\MfaService;
use Kneppetelt\Auth\Totp;
use Kneppetelt\Users\User;
use Kneppetelt\Users\UserRepository;
use Kneppetelt\Users\UserService;

final class AuthenticationTest extends IntegrationTestCase
{
    private const PASSWORD = 'violet rocket meadow 9';

    private function user(string $email = 'kim@example.test', bool $breakGlass = false): User
    {
        $password = $breakGlass ? 'violet rocket meadow lantern 9' : self::PASSWORD;

        return $this->app->services->get(UserService::class)->create($email, 'Kim', 'staff', Actor::cli(), $password, $breakGlass);
    }

    private function auth(): Authenticator
    {
        return $this->app->services->get(Authenticator::class);
    }

    private function login(string $email, string $password, ?\Kneppetelt\Core\Session $session = null): string
    {
        return $this->auth()->attemptPassword($email, $password, $this->request(), $session ?? $this->session());
    }

    private function emailedCode(): string
    {
        preg_match('/\b(\d{6})\b/', $this->mail->last()->text, $m);

        return $m[1] ?? '';
    }

    public function testPasswordThenEmailCodeSignsIn(): void
    {
        $user = $this->user();
        $session = $this->session();

        $this->assertSame(Authenticator::RESULT_MFA, $this->login('KIM@example.test', self::PASSWORD, $session));
        $this->assertNull($session->authenticatedUserId(), 'Not signed in before the second step');

        $this->app->services->get(MfaService::class)->sendEmailCode($user, Actor::user($user));
        $pending = $this->auth()->pendingUser($session);
        $this->assertNotNull($pending);

        $auth = $this->auth();
        $this->assertSame(Authenticator::RESULT_INVALID, $auth->attemptSecondFactor($pending, 'email', '000000', $this->request(), $session));
        $this->assertSame(Authenticator::RESULT_OK, $auth->attemptSecondFactor($pending, 'email', $this->emailedCode(), $this->request(), $session));
        $this->assertSame($user->id, $session->authenticatedUserId());
    }

    public function testUnknownAccountAndWrongPasswordLookTheSame(): void
    {
        $this->user();

        $this->assertSame(Authenticator::RESULT_INVALID, $this->login('nobody@example.test', 'whatever'));
        $this->assertSame(Authenticator::RESULT_INVALID, $this->login('kim@example.test', 'whatever'));
    }

    public function testAccountLocksAfterFiveFailures(): void
    {
        $this->user();
        for ($i = 1; $i <= 4; $i++) {
            $this->assertSame(Authenticator::RESULT_INVALID, $this->login('kim@example.test', "wrong {$i}"));
        }
        $this->assertSame(Authenticator::RESULT_LOCKED, $this->login('kim@example.test', 'wrong 5'));
        $this->assertSame(Authenticator::RESULT_LOCKED, $this->login('kim@example.test', self::PASSWORD));

        $user = $this->app->services->get(UserRepository::class)->findByEmail('kim@example.test');
        $this->assertNotNull($user);
        $this->assertTrue($user->isLocked());
    }

    public function testTotpCodeWorksOnceAndRecoveryCodesOnce(): void
    {
        $user = $this->user();
        $mfa = $this->app->services->get(MfaService::class);
        $secret = Totp::generateSecret();
        // One fixed step, so the test cannot race the 30-second clock.
        $step = Totp::step();
        $codes = $mfa->confirmTotp($user, $secret, Totp::code($secret, $step), Actor::user($user));
        $this->assertIsArray($codes);
        $this->assertCount(10, $codes);
        $this->assertSame(['totp', 'email', 'recovery'], $mfa->methods($user));

        // The setup code is spent; the next step's code works once.
        $this->assertFalse($mfa->verifyTotp($user, Totp::code($secret, $step)));
        $next = Totp::code($secret, $step + 1);
        $this->assertTrue($mfa->verifyTotp($user, $next));
        $this->assertFalse($mfa->verifyTotp($user, $next));

        $this->assertTrue($mfa->verifyRecoveryCode($user, strtoupper($codes[0])));
        $this->assertFalse($mfa->verifyRecoveryCode($user, $codes[0]));
        $this->assertSame(9, $mfa->recoveryCodesLeft($user));
    }

    public function testBreakGlassAccountsCannotUseEmailCodes(): void
    {
        $user = $this->user('glass@example.test', true);
        $mfa = $this->app->services->get(MfaService::class);

        $this->assertNotContains('email', $mfa->methods($user));
        $this->assertTrue($mfa->isRequired($user));
        $this->expectException(\Kneppetelt\Core\UserError::class);
        $mfa->sendEmailCode($user, Actor::cli());
    }

    public function testBreakGlassSignInIsEmailedToAdmins(): void
    {
        $this->app->services->get(UserService::class)->create('ada@example.test', 'Ada', 'admin', Actor::cli(), self::PASSWORD);
        $user = $this->user('glass@example.test', true);
        $mfa = $this->app->services->get(MfaService::class);
        $secret = Totp::generateSecret();
        $step = Totp::step();
        $mfa->confirmTotp($user, $secret, Totp::code($secret, $step), Actor::user($user));

        $session = $this->session();
        $this->assertSame(Authenticator::RESULT_MFA, $this->login('glass@example.test', 'violet rocket meadow lantern 9', $session));
        $pending = $this->auth()->pendingUser($session);
        $this->assertNotNull($pending);
        $this->assertSame(
            Authenticator::RESULT_OK,
            $this->auth()->attemptSecondFactor($pending, 'totp', Totp::code($secret, $step + 1), $this->request(), $session),
        );

        $this->app->services->get(\Kneppetelt\Mail\Mailer::class)->processQueue();
        $this->assertStringContainsString('Break-glass sign-in: glass@example.test', $this->mail->last()->subject);
        $this->assertSame('ada@example.test', $this->mail->last()->toEmail);
    }

    public function testRememberedDeviceSkipsTheCodeUntilForgotten(): void
    {
        $user = $this->user();
        $other = $this->user('lee@example.test');
        $mfa = $this->app->services->get(MfaService::class);
        $auth = $this->auth();
        $try = fn (string $email, string $password, ?string $device): string
            => $auth->attemptPassword($email, $password, $this->request(), $this->session(), $device);
        $token = $mfa->rememberDevice($user, 'Firefox', '203.0.113.10', Actor::user($user));
        $this->assertNotNull($token);
        $this->assertSame(1, $mfa->rememberedDeviceCount($user));

        $session = $this->session();
        $this->assertSame(Authenticator::RESULT_OK, $auth->attemptPassword('kim@example.test', self::PASSWORD, $this->request(), $session, $token));
        $this->assertSame($user->id, $session->authenticatedUserId());

        // The password is still checked, and the token only works for its own user.
        $this->assertSame(Authenticator::RESULT_INVALID, $try('kim@example.test', 'wrong password!', $token));
        $this->assertSame(Authenticator::RESULT_MFA, $try('lee@example.test', self::PASSWORD, $token));
        $this->assertSame(Authenticator::RESULT_MFA, $try('kim@example.test', self::PASSWORD, 'made-up'));

        // Turning the setting off stops remembered devices at once.
        $this->app->settings->set('auth.mfa_remember_days', 0);
        $this->assertSame(Authenticator::RESULT_MFA, $try('kim@example.test', self::PASSWORD, $token));
        $this->app->settings->set('auth.mfa_remember_days', 30);

        // A password change signs out everywhere and forgets the device.
        $this->app->services->get(UserService::class)->setPassword($user, 'another long passphrase 7', Actor::cli());
        $this->assertSame(0, $mfa->rememberedDeviceCount($user));
        $this->assertSame(Authenticator::RESULT_MFA, $try('kim@example.test', 'another long passphrase 7', $token));
        $this->assertSame(0, $mfa->rememberedDeviceCount($other));
    }

    public function testBreakGlassAccountsAreNeverRemembered(): void
    {
        $user = $this->user('glass@example.test', true);
        $mfa = $this->app->services->get(MfaService::class);

        $this->assertSame(0, $mfa->rememberDays($user));
        $this->assertNull($mfa->rememberDevice($user, null, null, Actor::user($user)));
    }

    public function testAdminResetForgetsRememberedDevices(): void
    {
        $user = $this->user();
        $mfa = $this->app->services->get(MfaService::class);
        $mfa->rememberDevice($user, null, null, Actor::user($user));
        $mfa->reset($user, Actor::cli());
        $this->assertSame(0, $mfa->rememberedDeviceCount($user));
    }
}
