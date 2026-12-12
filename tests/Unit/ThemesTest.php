<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Core\Themes;
use PHPUnit\Framework\TestCase;

final class ThemesTest extends TestCase
{
    public function testShippedThemesAreFoundInConfiguredOrder(): void
    {
        $themes = (new Themes(dirname(__DIR__, 2) . '/themes'))->available(['dark', 'light']);

        $this->assertSame(['dark', 'light'], array_keys($themes));
        $this->assertSame('Dark', $themes['dark']['name']);
        $this->assertSame('dark', $themes['dark']['type']);
        $this->assertSame('themes/light/theme.css', $themes['light']['css']);
    }

    public function testUnknownAndUnsafeThemeNamesAreIgnored(): void
    {
        $themes = (new Themes(dirname(__DIR__, 2) . '/themes'))->available(['missing', '../assets', 'custom', 'light']);

        $this->assertSame(['light'], array_keys($themes));
    }
}
