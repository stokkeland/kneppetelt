<?php

declare(strict_types=1);

namespace Kneppetelt\Cli;

use Kneppetelt\Cli\Commands\AuditCommand;
use Kneppetelt\Cli\Commands\CheckCommand;
use Kneppetelt\Cli\Commands\ConfigCommand;
use Kneppetelt\Cli\Commands\CronCommand;
use Kneppetelt\Cli\Commands\FileCommand;
use Kneppetelt\Cli\Commands\GroupCommand;
use Kneppetelt\Cli\Commands\InstallCommand;
use Kneppetelt\Cli\Commands\MailCommand;
use Kneppetelt\Cli\Commands\MaintenanceCommand;
use Kneppetelt\Cli\Commands\MigrateCommand;
use Kneppetelt\Cli\Commands\ModuleCommand;
use Kneppetelt\Cli\Commands\RequestCommand;
use Kneppetelt\Cli\Commands\SettingsCommand;
use Kneppetelt\Cli\Commands\ShareCommand;
use Kneppetelt\Cli\Commands\SpaceCommand;
use Kneppetelt\Cli\Commands\TokenCommand;
use Kneppetelt\Cli\Commands\UpgradeCommand;
use Kneppetelt\Cli\Commands\UserCommand;
use Kneppetelt\Cli\Commands\VersionCommand;
use Kneppetelt\Core\App;
use Kneppetelt\Core\Translator;
use Kneppetelt\Core\UserError;
use Kneppetelt\Core\Version;

/**
 * Entry point for `bin/kneppetelt`: finds the command and runs it.
 *
 * `group:action` names (e.g. `user:create`) run the `group` command with the
 * action as its first argument.
 */
final class Application
{
    /** @var array<string, Command> */
    private array $commands = [];

    /** @param App|null $app an already built app (tests); otherwise built on first use */
    public function __construct(private readonly string $root, private ?App $app = null)
    {
        $app = fn (): App => $this->app ??= App::create($this->root);

        foreach (
            [
            new InstallCommand($root),
            new UpgradeCommand($root),
            new MigrateCommand($root),
            new CheckCommand($root),
            new MaintenanceCommand($root),
            new VersionCommand(),
            new UserCommand($app),
            new SettingsCommand($app),
            new ConfigCommand($app),
            new AuditCommand($app),
            new MailCommand($app),
            new CronCommand($app),
            new SpaceCommand($app),
            new GroupCommand($app),
            new ModuleCommand($app),
            new TokenCommand($app),
            new FileCommand($app),
            new ShareCommand($app),
            new RequestCommand($app),
            ] as $command
        ) {
            $this->commands[$command->name()] = $command;
        }
    }

    /** @param list<string> $argv */
    public function run(array $argv, ?Output $output = null): int
    {
        $output ??= new Output();
        $input = Input::fromArgv($argv);

        if (in_array($input->command, ['help', 'list'], true)) {
            return $this->help($input->argument(0), $output);
        }

        [$name, $input] = $this->resolve($input);
        if ($input->flag('help')) {
            return $this->help($name, $output);
        }

        $command = $this->commands[$name] ?? null;
        if ($command === null) {
            $output->error("Unknown command: {$input->command}");
            $output->line('Run `bin/kneppetelt help` for the list of commands.');

            return 2;
        }

        try {
            return $command->run($input, $output);
        } catch (UserError $e) {
            $output->error('Error: ' . Translator::load($this->root . '/lang', 'en')->get($e->key, $e->params));

            return 1;
        } catch (\Throwable $e) {
            $output->error('Error: ' . $e->getMessage());
            if ($input->flag('verbose')) {
                $output->error($e->getTraceAsString());
            }

            return 1;
        }
    }

    /** @return array{0: string, 1: Input} */
    private function resolve(Input $input): array
    {
        if (isset($this->commands[$input->command]) || !str_contains($input->command, ':')) {
            return [$input->command, $input];
        }

        [$group, $action] = explode(':', $input->command, 2);

        return [$group, $input->withAction($group, $action)];
    }

    private function help(?string $name, Output $output): int
    {
        if ($name !== null) {
            $name = explode(':', $name, 2)[0];
            if (isset($this->commands[$name])) {
                $output->line($this->commands[$name]->usage());

                return 0;
            }
        }

        $output->line('Kneppetelt ' . Version::NUMBER . ' command-line tool');
        $output->line();
        $output->line('Usage: php bin/kneppetelt <command> [options]');
        $output->line('Run commands as the web server user, e.g. `sudo -u www-data php bin/kneppetelt check`.');
        $output->line();
        $output->line('Commands:');
        foreach ($this->commands as $command) {
            $output->line(sprintf('  %-14s %s', $command->name(), $command->description()));
        }
        $output->line(sprintf('  %-14s %s', 'help <command>', 'Show help for a command'));
        $output->line();
        $output->line('Global options:');
        $output->line('  --token=...   act as a person, with a personal API token (or set KNEPPETELT_TOKEN)');
        $output->line('  --json        machine-readable output, for list and create actions');
        $output->line('  --verbose     show stack traces on errors');

        return 0;
    }
}
