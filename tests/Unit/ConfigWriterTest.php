<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Cli\ConfigWriter;
use PHPUnit\Framework\TestCase;

final class ConfigWriterTest extends TestCase
{
    public function testWrittenFileLoadsBackIdentically(): void
    {
        $values = [
            'app' => ['base_url' => 'https://example.com/files', 'key' => base64_encode(random_bytes(32))],
            'db' => ['host' => 'localhost', 'port' => 3306, 'password' => "it's \"quoted\" \\ \$notvar"],
            'themes' => ['available' => ['dark']],
            'empty' => [],
        ];

        $path = tempnam(sys_get_temp_dir(), 'cfg');
        try {
            ConfigWriter::write($path, $values);
            $loaded = require $path;
        } finally {
            unlink($path);
        }

        $this->assertSame($values, $loaded);
    }
}
