<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Applies numbered database migrations from migrations/, in order, once each.
 *
 * File names: `NNNN_short_name.sql` or `NNNN_short_name.php`.
 * - SQL files: statements end with `;` at the end of a line. Lines starting
 *   with `--` are comments.
 * - PHP files return `function (Database $db): void`.
 *
 * Migrations only move forward. A migration that has been applied must never
 * be edited: its SHA-256 checksum is stored, and `verify()` reports changes.
 * MariaDB commits DDL statements immediately, so a migration that fails part
 * way is not rolled back: keep each one small and focused.
 */
final class Migrator
{
    private const FILE_PATTERN = '/^(\d{4})_[a-z0-9_]+\.(sql|php)$/';

    public function __construct(
        private readonly Database $db,
        private readonly string $dir,
    ) {
    }

    /**
     * Migration files on disk, sorted by version.
     *
     * @return array<string, string> version (file name without extension) => path
     */
    public function available(): array
    {
        $files = [];
        foreach (scandir($this->dir) ?: [] as $name) {
            if (preg_match(self::FILE_PATTERN, $name) === 1) {
                $files[pathinfo($name, PATHINFO_FILENAME)] = $this->dir . '/' . $name;
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /** @return array<string, string> version => checksum */
    public function applied(): array
    {
        $this->ensureTable();
        $applied = [];
        foreach ($this->db->fetchAll('SELECT version, checksum FROM schema_migrations ORDER BY version') as $row) {
            $applied[(string) $row['version']] = (string) $row['checksum'];
        }

        return $applied;
    }

    /** @return array<string, string> version => path, not yet applied */
    public function pending(): array
    {
        return array_diff_key($this->available(), $this->applied());
    }

    /**
     * Problems with migrations already applied: edited after being applied, or
     * missing from disk.
     *
     * @return list<string>
     */
    public function verify(): array
    {
        $problems = [];
        $available = $this->available();
        foreach ($this->applied() as $version => $checksum) {
            if (!isset($available[$version])) {
                $problems[] = "Applied migration {$version} is missing from migrations/.";
            } elseif (!hash_equals($checksum, self::checksum($available[$version]))) {
                $problems[] = "Applied migration {$version} has been changed since it was applied.";
            }
        }

        return $problems;
    }

    /**
     * Applies every pending migration in order. Stops at the first failure.
     *
     * @param callable(string): void|null $progress called with each version before it runs
     * @return list<string> versions applied
     */
    public function migrate(?callable $progress = null): array
    {
        $problems = $this->verify();
        if ($problems !== []) {
            throw new \RuntimeException("Refusing to migrate:\n- " . implode("\n- ", $problems));
        }

        $done = [];
        foreach ($this->pending() as $version => $path) {
            if ($progress !== null) {
                $progress($version);
            }

            if (str_ends_with($path, '.php')) {
                $migration = (static fn (string $p): mixed => require $p)($path);
                if (!is_callable($migration)) {
                    throw new \RuntimeException("Migration {$version} must return a callable.");
                }
                $migration($this->db);
            } else {
                foreach (self::splitSql((string) file_get_contents($path)) as $statement) {
                    $this->db->pdo()->exec($statement);
                }
            }

            $this->db->execute(
                'INSERT INTO schema_migrations (version, checksum, applied_at) VALUES (?, ?, UTC_TIMESTAMP())',
                [$version, self::checksum($path)],
            );
            $done[] = $version;
        }

        return $done;
    }

    /**
     * Splits an SQL file into statements: each ends with `;` at the end of a
     * line. Comment lines (`--`) and blank lines are dropped.
     *
     * @return list<string>
     */
    public static function splitSql(string $sql): array
    {
        $statements = [];
        $buffer = [];
        foreach (preg_split('/\R/', $sql) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                continue;
            }
            $buffer[] = rtrim($line);
            if (str_ends_with($trimmed, ';')) {
                $statement = rtrim(trim(implode("\n", $buffer)), ';');
                if (trim($statement) !== '') {
                    $statements[] = $statement;
                }
                $buffer = [];
            }
        }
        if (trim(implode('', $buffer)) !== '') {
            $statements[] = trim(implode("\n", $buffer));
        }

        return $statements;
    }

    public static function checksum(string $path): string
    {
        // Normalize line endings so a Windows checkout does not look "changed".
        return hash('sha256', str_replace("\r\n", "\n", (string) file_get_contents($path)));
    }

    private function ensureTable(): void
    {
        $this->db->pdo()->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(191) NOT NULL PRIMARY KEY,
                checksum CHAR(64) NOT NULL,
                applied_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        );
    }
}
