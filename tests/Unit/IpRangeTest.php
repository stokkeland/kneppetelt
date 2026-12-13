<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Core\IpRange;
use Kneppetelt\Core\UserError;
use PHPUnit\Framework\TestCase;

final class IpRangeTest extends TestCase
{
    public function testRanges(): void
    {
        $this->assertTrue(IpRange::contains('203.0.113.0/24', '203.0.113.77'));
        $this->assertFalse(IpRange::contains('203.0.113.0/24', '203.0.114.1'));
        $this->assertTrue(IpRange::contains('10.0.0.0/9', '10.127.255.255'));
        $this->assertFalse(IpRange::contains('10.0.0.0/9', '10.128.0.0'));
        $this->assertTrue(IpRange::contains('198.51.100.5', '198.51.100.5'));
        $this->assertTrue(IpRange::contains('2001:db8::/32', '2001:db8:1::5'));
        $this->assertFalse(IpRange::contains('2001:db8::/32', '203.0.113.1'), 'IPv4 never matches an IPv6 range');
        $this->assertFalse(IpRange::contains('203.0.113.0/33', '203.0.113.1'));
        $this->assertTrue(IpRange::matchesAny('192.0.2.1', ['203.0.113.0/24', '192.0.2.0/30']));
    }

    public function testParseList(): void
    {
        $this->assertSame(['203.0.113.0/24', '2001:db8::/32'], IpRange::parseList(" 203.0.113.0/24,\n2001:db8::/32 "));
        $this->assertSame([], IpRange::parseList(''));
        $this->expectException(UserError::class);
        IpRange::parseList('203.0.113.0/24, office');
    }
}
