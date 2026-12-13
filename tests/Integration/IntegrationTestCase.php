<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Core\App;
use Kneppetelt\Core\Migrator;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Session;
use Kneppetelt\Mail\Mailer;
use PHPUnit\Framework\TestCase;

/**
 * Base for tests against a real MariaDB database.
 *
 * Runs only when KNEPPETELT_TEST_CONFIG names a config file whose
 * `testing.allow_reset` is true: EVERY TABLE in that database is dropped
 * before each test. Never point it at a database holding real data.
 */
abstract class IntegrationTestCase extends TestCase
{
    protected App $app;

    /** Emails "sent" during the test. */
    protected FakeTransport $mail;

    protected function setUp(): void
    {
        $config = getenv('KNEPPETELT_TEST_CONFIG');
        if (!is_string($config) || $config === '' || !is_file($config)) {
            $this->markTestSkipped('Set KNEPPETELT_TEST_CONFIG to a config file for a throwaway MariaDB database.');
        }
        $values = require $config;
        if (($values['testing']['allow_reset'] ?? false) !== true) {
            $this->markTestSkipped('The test config must set testing.allow_reset = true (all tables are dropped).');
        }

        putenv('KNEPPETELT_CONFIG=' . $config);
        $this->app = App::create(dirname(__DIR__, 2));
        $this->resetDatabase();

        $this->mail = new FakeTransport();
        $this->app->services->get(Mailer::class)->useTransport($this->mail);
    }

    protected function request(string $ip = '203.0.113.10'): Request
    {
        return new Request('POST', '/login', [], [], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => 'phpunit']);
    }

    protected function session(): Session
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return new Session('test-token', null, false, [], true, $now, $now);
    }

    /** @return resource an in-memory stream holding $content, rewound */
    protected function stream(string $content = '')
    {
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('Cannot open a memory stream.');
        }
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }

    private function resetDatabase(): void
    {
        $db = $this->app->db ?? throw new \RuntimeException('No database configured.');
        $db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($db->fetchAll('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()') as $row) {
            $db->pdo()->exec('DROP TABLE `' . str_replace('`', '', (string) $row['t']) . '`');
        }
        $db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
        (new Migrator($db, $this->app->root . '/migrations'))->migrate();
    }
}
