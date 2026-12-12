<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Runtime settings: values admins change from the UI or CLI, stored in the
 * `settings` table as JSON. A setting not stored in the database falls back to
 * the file configuration ({@see Config}), so every setting has a default.
 */
final class Settings
{
    /** @var array<string, mixed>|null */
    private ?array $stored = null;

    public function __construct(
        private readonly Config $config,
        private readonly ?Database $db,
    ) {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $stored = $this->stored();
        if (array_key_exists($key, $stored)) {
            return $stored[$key];
        }

        return $this->config->get($key, $default);
    }

    /** Stores a runtime setting. $updatedBy is the acting user's id, if any. */
    public function set(string $key, mixed $value, ?int $updatedBy = null): void
    {
        if ($this->db === null) {
            throw new \RuntimeException('Settings cannot be saved before the database is configured.');
        }

        $this->db->execute(
            'INSERT INTO settings (name, value, updated_by, created_at, updated_at)
             VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by), updated_at = UTC_TIMESTAMP()',
            [$key, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $updatedBy],
        );
        $this->stored = null;
    }

    /** Removes a runtime setting, so the file configuration applies again. */
    public function reset(string $key): void
    {
        $this->db?->execute('DELETE FROM settings WHERE name = ?', [$key]);
        $this->stored = null;
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        if ($this->stored !== null) {
            return $this->stored;
        }

        $this->stored = [];
        if ($this->db === null) {
            return $this->stored;
        }

        try {
            foreach ($this->db->fetchAll('SELECT name, value FROM settings') as $row) {
                $this->stored[(string) $row['name']] = json_decode((string) $row['value'], true, 512, JSON_THROW_ON_ERROR);
            }
        } catch (\PDOException) {
            // The settings table does not exist yet (fresh install, before
            // migrations). File configuration applies.
        }

        return $this->stored;
    }
}
