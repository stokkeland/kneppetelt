<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Admin\SettingsRegistry;
use Kneppetelt\Cli\Acting;
use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\ConfigReference;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\App;
use Kneppetelt\Core\Config;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\UploadService;

/**
 * `config:list` and `config:doc`: the file-only configuration (config/local.php
 * over config/defaults.php). Runtime settings are under `settings:*`.
 */
final class ConfigCommand implements Command
{
    /** @param \Closure(): App $app */
    public function __construct(private readonly \Closure $app)
    {
    }

    public function name(): string
    {
        return 'config';
    }

    public function description(): string
    {
        return 'File configuration (config/local.php): config:list, config:doc KEY';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt config:list [--json]
              php bin/kneppetelt config:doc KEY [--json]

            Shows the configuration that lives only in files: the database login,
            app.base_url, the encryption keys, logging, ClamAV, upload limits and the
            hard module switches. Values come from config/local.php (L) or, when it
            does not set them, from config/defaults.php (D). Secrets show only
            whether they are set.

            Change these by editing config/local.php; they cannot be changed with
            settings:set. Settings that admins change at runtime are listed by
            settings:list instead.

            config:list also warns about keys in config/local.php that Kneppetelt
            does not know, which are usually typos.

            Only for the local system: a --token is refused.
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $app = ($this->app)();
        if ($input->option('token') !== null || (getenv('KNEPPETELT_TOKEN') ?: '') !== '') {
            // The file holds the database login and encryption keys: only for someone at the server.
            throw new UserError('cli.error.local_only');
        }
        $config = $app->config;
        $defaults = self::defaults($app->root);
        $runtime = $this->runtimeKeys($app);

        $fileKeys = array_values(array_filter(array_keys(self::flatten($defaults)), static fn (string $k): bool => !in_array($k, $runtime, true)));
        $localKeys = array_keys(self::localValues($config));

        switch ($input->argument(0, '')) {
            case 'list':
                $rows = [];
                foreach ($fileKeys as $key) {
                    $rows[$key] = [
                        'source' => $config->isSetLocally($key) ? 'local' : 'default',
                        'value' => self::shown($key, $config->get($key)),
                    ];
                }
                $unknown = array_values(array_filter(
                    $localKeys,
                    static fn (string $k): bool => !in_array($k, $fileKeys, true) && !in_array($k, $runtime, true),
                ));
                $inFile = array_values(array_filter($localKeys, static fn (string $k): bool => in_array($k, $runtime, true)));
                if ($input->flag('json')) {
                    $output->json(['config' => $rows, 'unknown_keys' => $unknown, 'runtime_keys_in_file' => $inFile]);

                    return 0;
                }
                foreach ($rows as $key => $row) {
                    $output->line(sprintf('%s  %-30s %s', $row['source'] === 'local' ? 'L' : 'D', $key, self::display($key, $row['value'])));
                }
                $output->line();
                $output->line('L = config/local.php, D = default (config/defaults.php). Details: config:doc KEY');
                if ($inFile !== []) {
                    $output->line('Also set in config/local.php, as defaults for runtime settings (see settings:list): ' . implode(', ', $inFile));
                }
                foreach ($unknown as $key) {
                    $output->warn("Unknown key in config/local.php: {$key} (a typo?). It has no effect.");
                }

                return 0;

            case 'doc':
            case 'get':
                $key = (string) $input->argument(1, '');
                if (in_array($key, $runtime, true)) {
                    $output->line("{$key} is a runtime setting: see `php bin/kneppetelt settings:doc {$key}`.");

                    return 0;
                }
                if (!in_array($key, $fileKeys, true)) {
                    $output->error("Unknown configuration key '{$key}'. Run config:list.");
                    $similar = array_values(array_filter($fileKeys, static function (string $name) use ($key): bool {
                        similar_text($name, $key, $percent);

                        return $key !== '' && (str_contains($name, $key) || $percent >= 75);
                    }));
                    if ($similar !== []) {
                        $output->error('Did you mean: ' . implode(', ', array_slice($similar, 0, 5)) . '?');
                    }

                    return 1;
                }
                $doc = [
                    'key' => $key,
                    'help' => ConfigReference::KEYS[$key][0] ?? null,
                    'see' => ConfigReference::KEYS[$key][1] ?? null,
                    'source' => $config->isSetLocally($key) ? 'local' : 'default',
                    'current' => self::shown($key, $config->get($key)),
                    'default' => self::shown($key, (new Config($defaults))->get($key)),
                ];
                if ($input->flag('json')) {
                    $output->json($doc);

                    return 0;
                }
                $output->line($key);
                if ($doc['help'] !== null) {
                    $output->line('  ' . $doc['help']);
                }
                $output->line();
                $fromLocal = $doc['source'] === 'local';
                $output->line(sprintf(
                    '  %-9s %s   [%s] %s',
                    'Current:',
                    self::display($key, $doc['current']),
                    $fromLocal ? 'L' : 'D',
                    $fromLocal ? 'from config/local.php' : 'the default',
                ));
                $output->line(sprintf('  %-9s %s   (config/defaults.php)', 'Default:', self::display($key, $doc['default'])));
                if ($doc['see'] !== null) {
                    $output->line(sprintf('  %-9s %s', 'See:', $doc['see']));
                }
                $output->line();
                $group = explode('.', $key)[0];
                $output->line("  Change it in config/local.php (inside its '{$group}' entry, if the file already has one):");
                $output->line('    ' . self::snippet($key, in_array($key, ConfigReference::SECRETS, true) ? '...' : $config->get($key)));
                $output->line('  It applies to the next page and the next command; no restart is needed.');

                return 0;

            default:
                $output->line($this->usage());

                return 2;
        }
    }

    /** @return list<string> keys admins change at runtime (settings:*) */
    private function runtimeKeys(App $app): array
    {
        try {
            return array_merge(...array_map('array_keys', array_values($app->services->get(SettingsRegistry::class)->groups())));
        } catch (\Throwable) {
            // Without a database the registry cannot be built: treat every documented key as file-only.
            return [];
        }
    }

    /** @return array<array-key, mixed> */
    private static function defaults(string $root): array
    {
        $file = $root . '/config/defaults.php';
        $values = is_file($file) ? require $file : [];

        return is_array($values) ? $values : [];
    }

    /**
     * The leaf keys config/local.php sets.
     *
     * @return array<string, true>
     */
    private static function localValues(Config $config): array
    {
        $local = [];
        $walk = static function (array $values, string $prefix) use (&$walk, &$local, $config): void {
            foreach ($values as $name => $value) {
                $key = $prefix . $name;
                if (!$config->isSetLocally($key)) {
                    continue;
                }
                if (is_array($value) && $value !== [] && !array_is_list($value)) {
                    $walk($value, $key . '.');
                } else {
                    $local[$key] = true;
                }
            }
        };
        $walk($config->all(), '');

        return $local;
    }

    /**
     * Leaf keys of a nested array, as dot paths. Lists count as one value.
     *
     * @param array<array-key, mixed> $values
     * @return array<string, mixed>
     */
    private static function flatten(array $values, string $prefix = ''): array
    {
        $out = [];
        foreach ($values as $name => $value) {
            if (is_array($value) && $value !== [] && !array_is_list($value)) {
                $out += self::flatten($value, $prefix . $name . '.');
            } else {
                $out[$prefix . $name] = $value;
            }
        }

        return $out;
    }

    /** The value to show: secrets become whether they are set. */
    private static function shown(string $key, mixed $value): mixed
    {
        if (in_array($key, ConfigReference::SECRETS, true)) {
            return is_string($value) && $value !== '';
        }

        return $value;
    }

    private static function display(string $key, mixed $value): string
    {
        if (in_array($key, ConfigReference::SECRETS, true)) {
            return $value === true ? '(set, hidden)' : '(not set)';
        }
        if (is_array($value)) {
            return '[' . implode(', ', array_map(static fn ($v): string => var_export($v, true), $value)) . ']';
        }
        $text = var_export($value, true);
        if (is_int($value) && str_ends_with($key, '_bytes')) {
            $text .= ' (' . UploadService::formatBytes($value) . ')';
        }

        return $text;
    }

    /** A config/local.php line that sets $key, e.g. 'scan' => ['socket' => '...'],. */
    private static function snippet(string $key, mixed $value): string
    {
        $parts = explode('.', $key);
        $inner = is_array($value)
            ? '[' . implode(', ', array_map(static fn ($v): string => var_export($v, true), $value)) . ']'
            : ($value === '...' ? "'...'" : var_export($value, true));
        $leaf = array_pop($parts);
        $code = var_export($leaf, true) . ' => ' . $inner;
        while ($parts !== []) {
            $code = var_export(array_pop($parts), true) . ' => [' . $code . ']';
        }

        return $code . ',';
    }
}
