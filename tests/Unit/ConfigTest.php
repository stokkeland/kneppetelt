<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Core\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testMergeOverridesNestedKeysAndKeepsOthers(): void
    {
        $merged = Config::merge(
            ['db' => ['host' => 'localhost', 'port' => 3306], 'app' => ['debug' => false]],
            ['db' => ['host' => 'db.internal']],
        );

        $this->assertSame(['host' => 'db.internal', 'port' => 3306], $merged['db']);
        $this->assertSame(['debug' => false], $merged['app']);
    }

    public function testMergeReplacesListsWhole(): void
    {
        $merged = Config::merge(['themes' => ['available' => ['light', 'dark']]], ['themes' => ['available' => ['dark']]]);

        $this->assertSame(['dark'], $merged['themes']['available']);
    }

    public function testGetByDotPath(): void
    {
        $config = new Config(['db' => ['host' => 'localhost', 'password' => null]]);

        $this->assertSame('localhost', $config->get('db.host'));
        $this->assertNull($config->get('db.password', 'default'));
        $this->assertSame('default', $config->get('db.missing', 'default'));
        $this->assertSame('default', $config->get('db.host.deeper', 'default'));
        $this->assertTrue($config->has('db.password'));
        $this->assertFalse($config->has('db.missing'));
    }

    public function testKnowsWhichValuesTheLocalFileSets(): void
    {
        $local = ['links' => ['default_ttl_days' => 14]];
        $config = new Config(Config::merge(['links' => ['default_ttl_days' => 30, 'max_ttl_days' => 365]], $local), '/x/local.php', $local);

        $this->assertTrue($config->isSetLocally('links.default_ttl_days'));
        $this->assertFalse($config->isSetLocally('links.max_ttl_days'));
        $this->assertFalse($config->isSetLocally('links.default_ttl_days.deeper'));
        $this->assertSame(14, $config->get('links.default_ttl_days'));
    }

    public function testNotInstalledWithoutLocalFile(): void
    {
        $this->assertFalse((new Config([]))->isInstalled());
        $this->assertTrue((new Config([], '/etc/kneppetelt/local.php'))->isInstalled());
    }

    public function testShippedDefaultsLoad(): void
    {
        $defaults = require dirname(__DIR__, 2) . '/config/defaults.php';

        $this->assertSame(30, $defaults['links']['default_ttl_days']);
        $this->assertSame(5, $defaults['links']['sensitive_max_downloads_per_recipient']);
        $this->assertSame(20 * 1024 ** 3, $defaults['spaces']['default_quota_bytes']);
        $this->assertSame(['light', 'dark'], $defaults['themes']['available']);
    }
}
