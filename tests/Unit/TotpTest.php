<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Auth\Totp;
use PHPUnit\Framework\TestCase;

final class TotpTest extends TestCase
{
    /** RFC 6238 appendix B, SHA-1 key "12345678901234567890"; last 6 of the 8-digit values. */
    public function testRfc6238Vectors(): void
    {
        $secret = Totp::base32Encode('12345678901234567890');
        $vectors = [59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037'];

        foreach ($vectors as $time => $expected) {
            $this->assertSame($expected, Totp::code($secret, Totp::step($time)), "time {$time}");
        }
    }

    public function testBase32KnownValuesAndRoundTrip(): void
    {
        // RFC 4648 section 10 (without padding).
        $this->assertSame('MZXW6YTBOI', Totp::base32Encode('foobar'));
        $this->assertSame('MZXW6', Totp::base32Encode('foo'));
        $this->assertSame('foobar', Totp::base32Decode('mzxw6ytboi'));

        $bytes = random_bytes(20);
        $this->assertSame($bytes, Totp::base32Decode(Totp::base32Encode($bytes)));
        $this->assertSame(32, strlen(Totp::generateSecret()));
    }

    public function testVerifyAcceptsOneStepOfDriftOnly(): void
    {
        $secret = Totp::generateSecret();
        $now = 1_800_000_000;
        $step = Totp::step($now);

        $this->assertSame($step, Totp::verify($secret, Totp::code($secret, $step), null, $now));
        $this->assertSame($step - 1, Totp::verify($secret, Totp::code($secret, $step - 1), null, $now));
        $this->assertSame($step + 1, Totp::verify($secret, Totp::code($secret, $step + 1), null, $now));
        $this->assertNull(Totp::verify($secret, Totp::code($secret, $step + 2), null, $now));
        $this->assertNull(Totp::verify($secret, Totp::code($secret, $step - 2), null, $now));
    }

    public function testVerifyRefusesReplayedSteps(): void
    {
        $secret = Totp::generateSecret();
        $now = 1_800_000_000;
        $code = Totp::code($secret, Totp::step($now));

        $this->assertNull(Totp::verify($secret, $code, Totp::step($now), $now));
    }

    public function testVerifyRejectsMalformedCodes(): void
    {
        $secret = Totp::generateSecret();
        foreach (['', '12345', '1234567', 'abcdef', '12 34 5x'] as $code) {
            $this->assertNull(Totp::verify($secret, $code));
        }
    }

    public function testUriContainsIssuerAccountAndSecret(): void
    {
        $uri = Totp::uri('Acme Files', 'a@b.test', 'JBSWY3DPEHPK3PXP');

        $this->assertStringContainsString('otpauth://totp/Acme%20Files:a%40b.test?', $uri);
        $this->assertStringContainsString('secret=JBSWY3DPEHPK3PXP', $uri);
        $this->assertStringContainsString('issuer=Acme%20Files', $uri);
    }
}
