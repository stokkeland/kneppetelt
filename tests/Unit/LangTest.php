<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Every lang key used in code or templates must exist in lang/en.php. */
final class LangTest extends TestCase
{
    /** Configuration keys use the same dotted style; reads of these are not lang keys. */
    private const CONFIG_PREFIXES = [
        'app', 'db', 'mail', 'auth', 'session', 'mfa', 'themes', 'branding', 'links', 'spaces',
        'uploads', 'audit', 'log', 'modules', 'source', 'items', 'scan', 'layout',
    ];

    public function testAllUsedKeysExist(): void
    {
        $root = dirname(__DIR__, 2);
        $messages = require $root . '/lang/en.php';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src'));
        $paths = [];
        foreach ($files as $file) {
            $paths[] = (string) $file;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/templates')) as $file) {
            $paths[] = (string) $file;
        }

        // Literal keys passed to t()/text()/get(), UserError, flash(), and the
        // error keys returned from services ('xxx.error.yyy' style strings).
        $patterns = [
            '/->(?:t|text|get)\(\'([a-z0-9_]+(?:\.[a-z0-9_]+)+)\'(?=\s*[,)])/',
            '/new UserError\(\'([a-z0-9_.]+)\'/',
            '/->flash\(\'[a-z]+\', \'([a-z0-9_.]+)\'/',
            '/return \'([a-z_]+\.error\.[a-z_]+)\';/',
        ];

        $missing = [];
        foreach ($paths as $path) {
            if (!str_ends_with($path, '.php')) {
                continue;
            }
            $code = (string) file_get_contents($path);
            foreach ($patterns as $pattern) {
                preg_match_all($pattern, $code, $matches);
                foreach ($matches[1] as $key) {
                    // Config and settings keys share the dot style; skip those reads.
                    $configKey = '/^(' . implode('|', self::CONFIG_PREFIXES) . ')\./';
                    if (str_contains($path, 'Settings') || preg_match($configKey, $key) === 1) {
                        continue;
                    }
                    if (!array_key_exists($key, $messages)) {
                        $missing[$key] = basename($path);
                    }
                }
            }
        }

        $this->assertSame([], $missing, 'Missing lang keys: ' . json_encode($missing));
    }

    /** PHP keeps only the last of two equal array keys, silently: catch it here. */
    public function testNoDuplicateKeys(): void
    {
        preg_match_all("/^\\s*'([^']+)'\\s*=>/m", (string) file_get_contents(dirname(__DIR__, 2) . '/lang/en.php'), $m);
        $counts = array_count_values($m[1]);

        $this->assertSame([], array_keys(array_filter($counts, static fn (int $n): bool => $n > 1)));
    }

    public function testEveryEmailTemplateHasASubject(): void
    {
        $root = dirname(__DIR__, 2);
        $messages = require $root . '/lang/en.php';
        foreach (glob($root . '/templates/emails/*_text.php') ?: [] as $file) {
            $name = basename($file, '_text.php');
            $this->assertArrayHasKey("email.{$name}.subject", $messages);
            $this->assertFileExists($root . "/templates/emails/{$name}_html.php");
        }
    }
}
