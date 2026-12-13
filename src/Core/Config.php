<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * File-based configuration: config/defaults.php merged with config/local.php.
 *
 * Runtime settings stored in the database are layered on top by {@see Settings}.
 */
final class Config
{
    /** @param array<string, mixed> $values */
    /**
     * @param array<array-key, mixed> $values defaults merged with the local file
     * @param array<array-key, mixed> $local the local file alone, to tell where a value came from
     */
    public function __construct(
        private readonly array $values,
        private readonly ?string $localPath = null,
        private readonly array $local = [],
    ) {
    }

    public static function load(string $root): self
    {
        $defaults = self::requireArray($root . '/config/defaults.php');

        $env = getenv('KNEPPETELT_CONFIG');
        $localPath = is_string($env) && $env !== '' ? $env : $root . '/config/local.php';
        $local = is_file($localPath) ? self::requireArray($localPath) : [];

        return new self(self::merge($defaults, $local), is_file($localPath) ? $localPath : null, $local);
    }

    /**
     * Deep-merges $override into $base. Associative arrays merge key by key;
     * lists (such as themes.available) are replaced as a whole.
     *
     * @param array<array-key, mixed> $base
     * @param array<array-key, mixed> $override
     * @return array<array-key, mixed>
     */
    public static function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (
                is_array($value)
                && isset($base[$key])
                && is_array($base[$key])
                && !array_is_list($value)
                && !array_is_list($base[$key])
            ) {
                $base[$key] = self::merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    /** Reads a value by dot path, for example `db.host`. */
    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->values;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $value;
    }

    public function has(string $key): bool
    {
        $marker = new \stdClass();

        return $this->get($key, $marker) !== $marker;
    }

    /** True if config/local.php (not only config/defaults.php) sets $key. */
    public function isSetLocally(string $key): bool
    {
        $value = $this->local;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return false;
            }
            $value = $value[$part];
        }

        return true;
    }

    /** The value config/local.php gives $key, or $default when it does not set it. */
    public function localValue(string $key, mixed $default = null): mixed
    {
        return $this->isSetLocally($key) ? (new self($this->local))->get($key, $default) : $default;
    }

    /** True once `bin/kneppetelt install` has written a local config file. */
    public function isInstalled(): bool
    {
        return $this->localPath !== null;
    }

    public function localPath(): ?string
    {
        return $this->localPath;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->values;
    }

    /** @return array<array-key, mixed> */
    private static function requireArray(string $path): array
    {
        $data = (static fn (string $p): mixed => require $p)($path);
        if (!is_array($data)) {
            throw new \RuntimeException("Configuration file must return an array: {$path}");
        }

        return $data;
    }
}
