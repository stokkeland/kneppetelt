<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Core\Url;
use PHPUnit\Framework\TestCase;

final class UrlTest extends TestCase
{
    public function testDomainRoot(): void
    {
        $url = new Url('https://files.example.com/');

        $this->assertSame('', $url->basePath());
        $this->assertSame('/app/spaces', $url->to('/app/spaces'));
        $this->assertSame('/', $url->to('/'));
        $this->assertSame('https://files.example.com/s/abc', $url->absolute('/s/abc'));
        $this->assertSame('/s/abc', $url->routePath('/s/abc'));
    }

    public function testSubdirectory(): void
    {
        $url = new Url('https://example.com/files');

        $this->assertSame('/files', $url->basePath());
        $this->assertSame('/files/app/spaces', $url->to('app/spaces'));
        $this->assertSame('/files/', $url->to('/'));
        $this->assertSame('https://example.com/files/s/abc', $url->absolute('/s/abc'));
    }

    public function testRoutePathStripsBaseAndRejectsOtherPaths(): void
    {
        $url = new Url('https://example.com/files');

        $this->assertSame('/', $url->routePath('/files'));
        $this->assertSame('/', $url->routePath('/files/'));
        $this->assertSame('/s/abc', $url->routePath('/files/s/abc'));
        $this->assertNull($url->routePath('/filesx/s/abc'));
        $this->assertNull($url->routePath('/other'));
    }

    public function testQueryStringIsEncoded(): void
    {
        $url = new Url('https://example.com');

        $this->assertSame('/search?q=a%20b%26c', $url->to('/search', ['q' => 'a b&c']));
    }

    public function testPortIsKept(): void
    {
        $this->assertSame('http://localhost:8080/x', (new Url('http://localhost:8080'))->absolute('/x'));
    }

    public function testAbsoluteNeedsBaseUrl(): void
    {
        $this->expectException(\LogicException::class);
        (new Url(''))->absolute('/x');
    }
}
