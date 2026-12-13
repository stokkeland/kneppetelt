<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Core\Session;
use PHPUnit\Framework\TestCase;

final class SessionTest extends TestCase
{
    /** @param array<string, mixed> $data */
    private function session(array $data = []): Session
    {
        $now = new \DateTimeImmutable();

        return new Session('token', null, false, $data, true, $now, $now);
    }

    public function testCsrfTokenIsStableAndChecked(): void
    {
        $session = $this->session();
        $token = $session->csrfToken();

        $this->assertSame($token, $session->csrfToken());
        $this->assertTrue($session->validCsrf($token));
        $this->assertFalse($session->validCsrf('other'));
        $this->assertFalse($session->validCsrf(null));
        $this->assertFalse($this->session()->validCsrf(''));
    }

    public function testLoginNeedsMfaToCountAndRenewsIdAndCsrf(): void
    {
        $session = $this->session();
        $before = $session->csrfToken();

        $session->login(7, false);
        $this->assertSame(7, $session->userId());
        $this->assertNull($session->authenticatedUserId());
        $this->assertTrue($session->needsRegeneration());
        $this->assertNotSame($before, $session->csrfToken());

        $session->login(7, true);
        $this->assertSame(7, $session->authenticatedUserId());
    }

    public function testFlashIsShownOnceAndMalformedEntriesDropped(): void
    {
        $session = $this->session(['flash' => [['type' => 'x'], 'junk']]);
        $session->flash('success', 'account.saved', ['n' => 1]);

        $this->assertSame([['type' => 'success', 'key' => 'account.saved', 'params' => ['n' => 1]]], $session->takeFlash());
        $this->assertSame([], $session->takeFlash());
    }
}
