<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Maintenance mode, used while upgrading. While it is on, pages show a
 * maintenance notice and every request answers 503 with Retry-After.
 *
 * The flag is a file in var/, so it works even when the database is down.
 */
final class Maintenance
{
    public function __construct(private readonly string $flagFile)
    {
    }

    public static function forRoot(string $root): self
    {
        return new self($root . '/var/maintenance.json');
    }

    public function isOn(): bool
    {
        return is_file($this->flagFile);
    }

    public function enable(string $reason = 'upgrade'): void
    {
        $data = json_encode(['since' => gmdate('Y-m-d\TH:i:s\Z'), 'reason' => $reason], JSON_THROW_ON_ERROR);
        if (file_put_contents($this->flagFile, $data, LOCK_EX) === false) {
            throw new \RuntimeException("Cannot write maintenance flag: {$this->flagFile}");
        }
    }

    public function disable(): void
    {
        if (is_file($this->flagFile) && !unlink($this->flagFile)) {
            throw new \RuntimeException("Cannot remove maintenance flag: {$this->flagFile}");
        }
    }

    /** @return array{since?: string, reason?: string} */
    public function info(): array
    {
        if (!$this->isOn()) {
            return [];
        }
        $data = json_decode((string) file_get_contents($this->flagFile), true);

        return is_array($data) ? $data : [];
    }
}
