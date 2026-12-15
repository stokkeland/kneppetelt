<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Core\Version;
use PHPUnit\Framework\TestCase;

final class VersionTest extends TestCase
{
    public function testVersionIsTheLatestReleaseInTheChangelog(): void
    {
        $changelog = (string) file_get_contents(dirname(__DIR__, 2) . '/CHANGELOG.md');
        $this->assertSame(1, preg_match('/^## \[(\d+\.\d+\.\d+)\] - \d{4}-\d{2}-\d{2}$/m', $changelog, $m), 'a dated release');
        $release = $m[1] ?? '';
        $this->assertSame($release, Version::NUMBER);
        $this->assertStringContainsString("\n## [Unreleased]\n", $changelog, 'a place for the next changes');
        $this->assertStringContainsString("\n[{$release}]: ", $changelog, 'a link to the release');
    }
}
