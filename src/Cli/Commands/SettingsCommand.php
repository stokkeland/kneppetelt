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
        return 'Runtime settings: settings:list, settings:get KEY, settings:set KEY VALUE';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt settings:list [--json]
              php bin/kneppetelt settings:get KEY
              php bin/kneppetelt settings:set KEY VALUE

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
                    $all[$name] = ['group' => $group, 'type' => $definition['type'], 'value' => $registry->displayValue($name)];
                }
            }
            if ($input->flag('json')) {
                $output->json($all);
            } else {
                foreach ($all as $name => $setting) {
                    $output->line(sprintf('%-30s %s', $name, self::show($setting['type'], $setting['value'])));
                }
            }

            return 0;
        }

        $definition = $registry->definition($key);
        if ($definition === null) {
            $output->error("Unknown setting '{$key}'. Run settings:list.");

            return 1;
        }

        if ($action === 'get') {
            $output->line(self::show($definition['type'], $registry->displayValue($key)));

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

    private static function show(string $type, mixed $value): string
    {
        if ($type === 'secret') {
            return $value ? '(set, hidden)' : '(not set)';
        }

        return is_array($value) ? implode(',', array_map('strval', $value)) : var_export($value, true);
    }
}
