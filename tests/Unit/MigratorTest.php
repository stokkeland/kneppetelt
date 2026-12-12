<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Core\Database;
use Kneppetelt\Core\Migrator;
use PHPUnit\Framework\TestCase;

final class MigratorTest extends TestCase
{
    public function testSplitSqlOnLineEndingSemicolons(): void
    {
        $sql = <<<'SQL'
            -- A comment line
            CREATE TABLE a (
                id INT, -- trailing comment stays inside the statement
                note VARCHAR(10) DEFAULT 'x;y'
            );

            INSERT INTO a VALUES (1, 'z');
            SQL;

        $statements = Migrator::splitSql($sql);

        $this->assertCount(2, $statements);
        $this->assertStringContainsString("DEFAULT 'x;y'", $statements[0]);
        $this->assertStringContainsString('CREATE TABLE a', $statements[0]);
        $this->assertSame("INSERT INTO a VALUES (1, 'z')", $statements[1]);
    }

    public function testSplitSqlKeepsUnterminatedTail(): void
    {
        $this->assertSame(['SELECT 1', 'SELECT 2'], Migrator::splitSql("SELECT 1;\nSELECT 2"));
    }

    public function testAvailableFindsNumberedFilesInOrder(): void
    {
        $migrator = new Migrator(new Database([]), dirname(__DIR__, 2) . '/migrations');
        $available = $migrator->available();

        $this->assertArrayHasKey('0001_settings', $available);
        $this->assertSame(array_keys($available), $this->sorted(array_keys($available)));
    }

    public function testChecksumIgnoresLineEndingStyle(): void
    {
        $dir = sys_get_temp_dir();
        $lf = tempnam($dir, 'mig');
        $crlf = tempnam($dir, 'mig');
        file_put_contents($lf, "SELECT 1;\nSELECT 2;\n");
        file_put_contents($crlf, "SELECT 1;\r\nSELECT 2;\r\n");

        try {
            $this->assertSame(Migrator::checksum($lf), Migrator::checksum($crlf));
        } finally {
            unlink($lf);
            unlink($crlf);
        }
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values, SORT_STRING);

        return $values;
    }
}
