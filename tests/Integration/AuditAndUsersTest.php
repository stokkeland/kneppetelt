<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Auth\PasswordTokens;
use Kneppetelt\Core\UserError;
use Kneppetelt\Mail\Mailer;
use Kneppetelt\Users\UserRepository;
use Kneppetelt\Users\UserService;

final class AuditAndUsersTest extends IntegrationTestCase
{
    public function testAuditChainVerifiesAndDetectsEdits(): void
    {
        $audit = $this->app->services->get(AuditLog::class);
        $audit->record(Actor::cli(), 'test.one', 'thing', '1', ['a' => 1]);
        $audit->record(Actor::cli(), 'test.two', 'thing', '2', ['b' => 'ü']);
        $audit->record(Actor::cron(), 'test.three');

        $before = $audit->verify();
        $this->assertTrue($before['ok']);
        $this->assertSame(3, $before['rows']);

        $this->app->db?->execute("UPDATE audit_log SET details = '{\"a\":2}' WHERE action = 'test.one'");
        $after = $audit->verify();
        $this->assertFalse($after['ok']);
        $this->assertStringContainsString('changed', (string) $after['problem']);
    }

    public function testAuditRefusesToWriteInsideATransaction(): void
    {
        $audit = $this->app->services->get(AuditLog::class);
        $this->expectException(\LogicException::class);
        $this->app->db?->transaction(static fn () => $audit->record(Actor::cli(), 'test.in_tx'));
    }

    public function testInvitationLinkActivatesTheUserOnce(): void
    {
        $service = $this->app->services->get(UserService::class);
        $user = $service->create('new@example.test', 'New Person', 'staff', Actor::cli());
        $this->assertSame('invited', $user->status);

        $this->app->services->get(Mailer::class)->processQueue();
        if (preg_match('#/password/set/([A-Za-z0-9_-]{43})#', $this->mail->last()->text, $m) !== 1) {
            $this->fail('The invitation email has no link.');
        }
        $tokens = $this->app->services->get(PasswordTokens::class);
        $found = $tokens->peek($m[1]);
        $this->assertNotNull($found);
        $this->assertSame('invite', $found['purpose']);

        $this->assertTrue($tokens->consume($m[1]));
        $this->assertFalse($tokens->consume($m[1]));
        $service->setPassword($found['user'], 'violet rocket meadow 9', Actor::cli());

        $this->assertSame('active', $this->app->services->get(UserRepository::class)->findByEmail('new@example.test')?->status);
    }

    public function testLastAdminCannotBeDemotedOrDisabled(): void
    {
        $service = $this->app->services->get(UserService::class);
        $admin = $service->create('boss@example.test', 'Boss', 'admin', Actor::cli(), 'violet rocket meadow 9');

        try {
            $service->update($admin, 'Boss', 'staff', Actor::cli());
            $this->fail('Demoting the last admin must be refused.');
        } catch (UserError $e) {
            $this->assertSame('user.error.last_admin', $e->key);
        }

        $this->expectException(UserError::class);
        $service->setDisabled($admin, true, Actor::cli());
    }

    public function testSecretEmailBodiesAreWipedAfterSending(): void
    {
        $mailer = $this->app->services->get(Mailer::class);
        $mailer->sendNow('kim@example.test', null, 'login_code', ['code' => '123456', 'minutes' => 10]);
        $mailer->sendNow('kim@example.test', null, 'test', ['driver' => 'fake']);

        $rows = $this->app->db?->fetchAll('SELECT template, status, body_text FROM mail_queue ORDER BY id') ?? [];
        $this->assertSame('sent', $rows[0]['status']);
        $this->assertSame('[removed after sending]', $rows[0]['body_text']);
        $this->assertStringContainsString('fake', (string) $rows[1]['body_text']);
        $this->assertStringContainsString('123456', $this->mail->sent[0]->text);
    }
}
