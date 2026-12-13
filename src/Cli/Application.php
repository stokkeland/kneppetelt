<?php

declare(strict_types=1);

namespace Kneppetelt\Cli;

use Kneppetelt\Cli\Commands\CheckCommand;
use Kneppetelt\Cli\Commands\InstallCommand;
use Kneppetelt\Cli\Commands\MaintenanceCommand;
use Kneppetelt\Cli\Commands\MigrateCommand;
use Kneppetelt\Cli\Commands\UpgradeCommand;

/** Entry point for `bin/kneppetelt`: finds the command and runs it. */
final class Application
{
    /** @var array<string, Command> */
    private array $commands = [];

    public function __construct(private readonly string $root)
    {
        foreach (
            [
            new InstallCommand($root),
            new UpgradeCommand($root),
            new MigrateCommand($root),
            new CheckCommand($root),
            new MaintenanceCommand($root),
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

        if (in_array($input->command, ['help', 'list'], true) || $input->flag('help')) {
            return $this->help($input->command === 'help' ? $input->argument(0) : ($input->flag('help') ? $input->command : null), $output);
        }

        $command = $this->commands[$input->command] ?? null;
        if ($command === null) {
            $output->error("Unknown command: {$input->command}");
            $output->line('Run `bin/kneppetelt help` for the list of commands.');

            return 2;
        }

        try {
            return $command->run($input, $output);
        } catch (\Throwable $e) {
            $output->error('Error: ' . $e->getMessage());
            if ($input->flag('verbose')) {
                $output->error($e->getTraceAsString());
            }

            return 1;
        }
    }

    private function help(?string $name, Output $output): int
    {
        if ($name !== null && isset($this->commands[$name])) {
            $output->line($this->commands[$name]->usage());

            return 0;
        }

        $output->line('Kneppetelt command-line tool');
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
        $output->line('Global options: --verbose (show stack traces on errors)');

        return 0;
    }

    public function root(): string
    {
        return $this->root;
    }
}
