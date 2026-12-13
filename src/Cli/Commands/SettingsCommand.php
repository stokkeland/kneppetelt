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
        return 'Runtime settings: settings:list, settings:get KEY, settings:set KEY VALUE, settings:reset KEY';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt settings:list [--json]
              php bin/kneppetelt settings:get KEY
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

            return 1;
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
