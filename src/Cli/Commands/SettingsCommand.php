<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Admin\SettingsRegistry;
use Kneppetelt\Cli\Acting;
use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\App;
use Kneppetelt\Core\Translator;

/** `settings:*`: read and change runtime settings, with the same rules as the admin page. */
final class SettingsCommand implements Command
{
    /** @param \Closure(): App $app */
    public function __construct(private readonly \Closure $app)
    {
    }

    public function name(): string
    {
        return 'settings';
    }

    public function description(): string
    {
        return 'Runtime settings: settings:list, settings:get KEY [--doc], settings:doc KEY, settings:set, settings:reset';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt settings:list [--json]
              php bin/kneppetelt settings:get KEY [--doc]
              php bin/kneppetelt settings:doc KEY          (the same as settings:get KEY --doc)
              php bin/kneppetelt settings:list --doc       (documentation for every setting)
              php bin/kneppetelt settings:set KEY VALUE
              php bin/kneppetelt settings:reset KEY

            settings:list marks where each value comes from:
              S  set here: in Administration > Settings or with settings:set
              L  config/local.php (the server's configuration file)
              D  the default, from config/defaults.php
            A value set here (S) wins over the files. settings:reset KEY forgets it,
            so the L or D value applies again.

            Lists use commas: settings:set themes.available light,dark
            Booleans: 1/0, yes/no, true/false.
            Secrets (API keys): leave VALUE out to type it without it showing or
            landing in shell history: settings:set mail.resend_api_key
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $app = ($this->app)();
        $acting = Acting::resolve($input, $app);
        $acting->requireAdmin();
        $registry = $app->services->get(SettingsRegistry::class);
        $action = (string) $input->argument(0, 'list');
        $key = (string) $input->argument(1, '');

        if ($action === 'list') {
            $all = [];
            foreach ($registry->groups() as $group => $settings) {
                foreach ($settings as $name => $definition) {
                    $all[$name] = [
                        'group' => $group,
                        'type' => $definition['type'],
                        'value' => $registry->displayValue($name),
                        'source' => $registry->source($name),
                    ];
                }
            }
            if ($input->flag('doc')) {
                $docs = [];
                foreach (array_keys($all) as $name) {
                    $docs[$name] = $this->doc($app, $registry, $name);
                }
                if ($input->flag('json')) {
                    $output->json($docs);
                } else {
                    foreach ($docs as $doc) {
                        $this->printDoc($output, $doc);
                        $output->line();
                    }
                }

                return 0;
            }
            if ($input->flag('json')) {
                $output->json($all);
            } else {
                foreach ($all as $name => $setting) {
                    $output->line(sprintf('%s  %-38s %s', self::marker($setting['source']), $name, self::show($setting['type'], $setting['value'])));
                }
                $output->line();
                $output->line('S = set here (Administration > Settings or settings:set), L = config/local.php, D = default');
            }

            return 0;
        }

        $definition = $registry->definition($key);
        if ($definition === null) {
            $output->error("Unknown setting '{$key}'. Run settings:list.");
            $similar = array_values(array_filter(
                array_merge(...array_map('array_keys', array_values($registry->groups()))),
                static function (string $name) use ($key): bool {
                    similar_text($name, $key, $percent);

                    return $key !== '' && (str_contains($name, $key) || $percent >= 75);
                },
            ));
            if ($similar !== []) {
                $output->error('Did you mean: ' . implode(', ', array_slice($similar, 0, 5)) . '?');
            }

            return 1;
        }

        if ($action === 'doc' || ($action === 'get' && $input->flag('doc'))) {
            $doc = $this->doc($app, $registry, $key);
            if ($input->flag('json')) {
                $output->json($doc);
            } else {
                $this->printDoc($output, $doc);
            }

            return 0;
        }

        if ($action === 'get') {
            $source = $registry->source($key);
            $output->line(self::show($definition['type'], $registry->displayValue($key)));
            // Only on a terminal: scripts reading the value get just the value.
            if ($output->isInteractive()) {
                $output->info(self::marker($source) . ' ' . match ($source) {
                    'stored' => '(set here: Administration > Settings or settings:set)',
                    'local' => '(from config/local.php)',
                    default => '(default, from config/defaults.php)',
                });
            }

            return 0;
        }
        if ($action === 'reset') {
            $acting->requireWrite();
            $error = $registry->reset($key, $acting->actor);
            if ($error !== null) {
                $output->error(Translator::load($app->root . '/lang', 'en')->get($error, ['setting' => $key]));

                return 1;
            }
            $output->success("{$key} now uses " . ($registry->source($key) === 'local' ? 'config/local.php' : 'the default') . '.');

            return 0;
        }
        if ($action !== 'set') {
            $output->error($this->usage());

            return 2;
        }

        $raw = $input->argument(2);
        if ($raw === null && $definition['type'] === 'secret') {
            $raw = $output->ask("Value for {$key}", '', true);
        }
        if ($raw === null) {
            $output->error('Give a value.');

            return 2;
        }
        $value = $definition['type'] === 'multi' ? array_values(array_filter(array_map('trim', explode(',', $raw)))) : $raw;

        $acting->requireWrite();
        $error = $registry->update($key, $value, $acting->actor);
        if ($error !== null) {
            $output->error(Translator::load($app->root . '/lang', 'en')->get($error, ['setting' => $key]));

            return 1;
        }
        $output->success("{$key} saved.");

        return 0;
    }

    /**
     * Everything known about one setting: the admin page's label and help text,
     * where it is shown, its allowed values, and its value in each layer.
     *
     * @return array<string, mixed>
     */
    private function doc(App $app, SettingsRegistry $registry, string $key): array
    {
        $definition = $registry->definition($key) ?? ['type' => 'string'];
        $group = '';
        foreach ($registry->groups() as $name => $settings) {
            if (isset($settings[$key])) {
                $group = $name;
            }
        }
        $text = static function (string $langKey) use ($app): ?string {
            $value = $app->translator->get($langKey);

            return $value === $langKey ? null : $value;
        };
        $defaultsFile = $app->root . '/config/defaults.php';
        $defaults = new \Kneppetelt\Core\Config(is_file($defaultsFile) && is_array($loaded = require $defaultsFile) ? $loaded : []);
        $secret = $definition['type'] === 'secret';
        $source = $registry->source($key);

        return [
            'key' => $key,
            'label' => $text('setting.' . $key),
            'help' => $text('setting.' . $key . '.help'),
            'page' => 'Administration > Settings > ' . ($text('settings.group.' . $group) ?? $group),
            'type' => $definition['type'],
            'allowed' => self::allowed($definition),
            'source' => $source,
            // Secrets are never printed: only whether one is set.
            'current' => $registry->displayValue($key),
            'default' => $secret ? (string) $defaults->get($key, '') !== '' : $defaults->get($key),
            'local' => $app->config->isSetLocally($key)
                ? ($secret ? (string) $app->config->localValue($key, '') !== '' : $app->config->localValue($key))
                : null,
            'local_set' => $app->config->isSetLocally($key),
            'stored' => $app->settings->isStored($key),
        ];
    }

    /** @param array<string, mixed> $doc */
    private function printDoc(Output $output, array $doc): void
    {
        $type = (string) $doc['type'];
        $output->line($doc['key'] . ($doc['label'] !== null ? ' - ' . $doc['label'] : ''));
        if ($doc['help'] !== null) {
            $output->line('  ' . $doc['help']);
        }
        $output->line();
        $rows = [
            'Shown in' => (string) $doc['page'],
            'Type' => (string) $doc['allowed'],
            'Current' => self::show($type, $doc['current']) . '   [' . self::marker((string) $doc['source']) . '] ' . match ($doc['source']) {
                'stored' => 'set here (Administration > Settings or settings:set)',
                'local' => 'from config/local.php',
                default => 'the default',
            },
            'Default' => self::show($type, $doc['default']) . '   (config/defaults.php)',
            'local.php' => $doc['local_set'] ? self::show($type, $doc['local']) : 'not set',
        ];
        foreach ($rows as $label => $value) {
            $output->line(sprintf('  %-10s %s', $label . ':', $value));
        }
        $output->line();
        $output->line('  Change:  php bin/kneppetelt settings:set ' . $doc['key'] . ($type === 'secret' ? '   (asks for the value)' : ' VALUE'));
        if ($doc['stored']) {
            $back = $doc['local_set'] ? 'config/local.php' : 'the default';
            $output->line('  Undo:    php bin/kneppetelt settings:reset ' . $doc['key'] . "   (back to {$back})");
        }
    }

    /** @param array{type: string, min?: int, max?: int, options?: list<string>} $definition */
    private static function allowed(array $definition): string
    {
        return match ($definition['type']) {
            'bool' => 'yes or no (1/0, yes/no, true/false)',
            'int' => sprintf('whole number from %d to %d', $definition['min'] ?? 0, $definition['max'] ?? PHP_INT_MAX),
            'choice' => 'one of: ' . implode(', ', $definition['options'] ?? []),
            'multi' => 'one or more of: ' . implode(', ', $definition['options'] ?? []) . ' (separate with commas)',
            'email' => 'an email address',
            'secret' => 'secret text, stored encrypted and never shown',
            default => sprintf('text, %d to %d characters', $definition['min'] ?? 0, $definition['max'] ?? 1000),
        };
    }

    private static function marker(string $source): string
    {
        return match ($source) {
            'stored' => 'S',
            'local' => 'L',
            default => 'D',
        };
    }

    private static function show(string $type, mixed $value): string
    {
        if ($type === 'secret') {
            return $value ? '(set, hidden)' : '(not set)';
        }

        return is_array($value) ? implode(',', array_map('strval', $value)) : var_export($value, true);
    }
}
