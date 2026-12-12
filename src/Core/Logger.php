<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Application log for errors and warnings (not the audit log).
 *
 * Never pass tokens, passwords or file contents in $context.
 */
final class Logger
{
    private const LEVELS = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3];

    public function __construct(
        private readonly string $driver,
        private readonly string $minLevel,
        private readonly string $file,
    ) {
    }

    public static function fromConfig(Config $config, string $root): self
    {
        return new self(
            (string) $config->get('log.driver', 'file'),
            (string) $config->get('log.level', 'warning'),
            $root . '/var/log/app.log',
        );
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function log(string $level, string $message, array $context = []): void
    {
        if ((self::LEVELS[$level] ?? 3) < (self::LEVELS[$this->minLevel] ?? 2)) {
            return;
        }

        if ($this->driver === 'syslog') {
            $priority = match ($level) {
                'debug' => LOG_DEBUG,
                'info' => LOG_INFO,
                'warning' => LOG_WARNING,
                default => LOG_ERR,
            };
            openlog('kneppetelt', LOG_PID, LOG_USER);
            syslog($priority, $message . ($context === [] ? '' : ' ' . json_encode($context, JSON_UNESCAPED_SLASHES)));

            return;
        }

        $line = json_encode([
            'time' => gmdate('Y-m-d\TH:i:s\Z'),
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        // Logging must never break a request.
        @file_put_contents($this->file, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}
