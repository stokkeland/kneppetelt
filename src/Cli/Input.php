<?php

declare(strict_types=1);

namespace Kneppetelt\Cli;

/**
 * Parsed command-line arguments.
 *
 * Supports `--name=value`, `--flag` and positional arguments. Use `--` to end
 * option parsing.
 */
final class Input
{
    /**
     * @param list<string> $arguments positional arguments after the command name
     * @param array<string, string|true> $options
     */
    public function __construct(
        public readonly string $command,
        public readonly array $arguments,
        private readonly array $options,
    ) {
    }

    /** @param list<string> $argv including the script name */
    public static function fromArgv(array $argv): self
    {
        $args = array_slice($argv, 1);
        $positional = [];
        $options = [];
        $endOfOptions = false;

        foreach ($args as $arg) {
            if (!$endOfOptions && $arg === '--') {
                $endOfOptions = true;
            } elseif (!$endOfOptions && str_starts_with($arg, '--')) {
                $parts = explode('=', substr($arg, 2), 2);
                $options[$parts[0]] = $parts[1] ?? true;
            } else {
                $positional[] = $arg;
            }
        }

        return new self($positional[0] ?? 'help', array_slice($positional, 1), $options);
    }

    /** For `group:action`: the same input, run as `group` with `action` as argument 0. */
    public function withAction(string $group, string $action): self
    {
        return new self($group, [$action, ...$this->arguments], $this->options);
    }

    public function argument(int $index, ?string $default = null): ?string
    {
        return $this->arguments[$index] ?? $default;
    }

    public function option(string $name, ?string $default = null): ?string
    {
        $value = $this->options[$name] ?? null;

        return is_string($value) ? $value : $default;
    }

    public function flag(string $name): bool
    {
        return isset($this->options[$name]) && $this->options[$name] !== 'false' && $this->options[$name] !== '0';
    }

    public function hasOption(string $name): bool
    {
        return array_key_exists($name, $this->options);
    }
}
