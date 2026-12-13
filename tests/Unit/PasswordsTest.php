<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Auth\Passwords;
use PHPUnit\Framework\TestCase;

final class PasswordsTest extends TestCase
{
    public function testHashIsArgon2idAndVerifies(): void
    {
        $passwords = new Passwords();
        $hash = $passwords->hash('correct horse battery staple');

        $this->assertStringStartsWith('$argon2id$', $hash);
        $this->assertTrue($passwords->verify('correct horse battery staple', $hash));
        $this->assertFalse($passwords->verify('wrong', $hash));
        $this->assertFalse($passwords->needsRehash($hash));
    }

    public function testUnknownAccountAndHugeInputNeverVerify(): void
    {
        $passwords = new Passwords();

        $this->assertFalse($passwords->verify('anything', null));
        $this->assertFalse($passwords->verify(str_repeat('a', Passwords::MAX_LENGTH + 1), $passwords->hash('x')));
    }

    public function testPolicy(): void
    {
        $passwords = new Passwords(12);

        $this->assertSame([], $passwords->problems('violet rocket meadow 9', 'kim@example.test'));
        $this->assertContains('password.too_short', $passwords->problems('short', 'kim@example.test'));
        $this->assertContains('password.contains_email', $passwords->problems('kimberly-was-here-42', 'kimberly@example.test'));
        $this->assertContains('password.contains_product', $passwords->problems('my kneppetelt pass', 'a@b.test'));
        $this->assertContains('password.too_common', $passwords->problems('Password2026!', 'a@b.test'));
        $this->assertContains('password.too_common', $passwords->problems('aaaaaaaaaaaaaaaa', 'a@b.test'));
    }

    public function testBreakGlassNeedsTwentyCharacters(): void
    {
        $passwords = new Passwords(12, 20);

        $this->assertContains('password.too_short_break_glass', $passwords->problems('violet rocket 9x', 'a@b.test', true));
        $this->assertSame([], $passwords->problems('violet rocket meadow lantern', 'a@b.test', true));
    }

    public function testGeneratedPasswordsPassThePolicy(): void
    {
        $generated = Passwords::generate(24);

        $this->assertSame(24, strlen($generated));
        $this->assertSame([], (new Passwords())->problems($generated, 'a@b.test', true));
    }
}
