<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Core\Crypto;
use PHPUnit\Framework\TestCase;

final class CryptoTest extends TestCase
{
    private function crypto(): Crypto
    {
        return new Crypto(base64_encode(str_repeat('k', 32)), base64_encode(str_repeat('p', 32)));
    }

    public function testEncryptDecryptRoundTripWithFreshNonce(): void
    {
        $crypto = $this->crypto();
        $a = $crypto->encrypt('secret value', 'ctx');
        $b = $crypto->encrypt('secret value', 'ctx');

        $this->assertNotSame($a, $b);
        $this->assertStringStartsWith('v1:', $a);
        $this->assertSame('secret value', $crypto->decrypt($a, 'ctx'));
    }

    public function testWrongContextIsRefused(): void
    {
        $crypto = $this->crypto();
        $this->expectException(\RuntimeException::class);
        $crypto->decrypt($crypto->encrypt('x', 'totp:1'), 'totp:2');
    }

    public function testTamperingIsDetected(): void
    {
        $crypto = $this->crypto();
        $encrypted = $crypto->encrypt('payload');
        // Change a character in the middle: the last base64 character can carry unused padding bits.
        $at = intdiv(strlen($encrypted), 2);
        $tampered = substr_replace($encrypted, $encrypted[$at] === 'A' ? 'B' : 'A', $at, 1);

        $this->expectException(\RuntimeException::class);
        $crypto->decrypt($tampered);
    }

    public function testKeysMustBe256Bits(): void
    {
        $this->expectException(\RuntimeException::class);
        new Crypto(base64_encode('short'), base64_encode(str_repeat('p', 32)));
    }

    public function testHashIsKeyedAndPurposeBound(): void
    {
        $crypto = $this->crypto();
        $other = new Crypto(base64_encode(str_repeat('k', 32)), base64_encode(str_repeat('q', 32)));

        $this->assertSame($crypto->hash('t', 'session'), $crypto->hash('t', 'session'));
        $this->assertNotSame($crypto->hash('t', 'session'), $crypto->hash('t', 'password-token'));
        $this->assertNotSame($crypto->hash('t', 'session'), $other->hash('t', 'session'));
        $this->assertSame(64, strlen($crypto->hash('t', 'x')));
    }

    public function testTokensAndCodes(): void
    {
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', Crypto::token());
        $this->assertMatchesRegularExpression('/^\d{6}$/', Crypto::numericCode());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', Crypto::uuid());
        $this->assertSame('hello', Crypto::base64urlDecode(Crypto::base64url('hello')));
        $this->assertNull(Crypto::base64urlDecode('not/base64url'));
    }
}
