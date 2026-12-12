<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\Config;
use Kneppetelt\Core\Database;
use Kneppetelt\Core\Migrator;

final class MigrateCommand implements Command
{
    public function __construct(private readonly string $root)
    {
    }

    public function name(): string
    {
        return 'migrate';
    }

    public function description(): string
    {
        return 'Apply pending database migrations (--status to list them)';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage: php bin/kneppetelt migrate [--status]

            Applies every pending migration in migrations/, in order. Usually run
            for you by `upgrade`.

            Options:
              --status   List applied and pending migrations without changing anything
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $config = Config::load($this->root);
        if (!$config->isInstalled()) {
            $output->error('Not installed: run `bin/kneppetelt install` first.');

            return 1;
        }

        $migrator = new Migrator(Database::fromConfig($config), $this->root . '/migrations');

        if ($input->flag('status')) {
            $applied = $migrator->applied();
            foreach ($migrator->available() as $version => $path) {
                $output->status(isset($applied[$version]) ? 'ok' : 'warn', $version, isset($applied[$version]) ? 'applied' : 'pending');
            }
            foreach ($migrator->verify() as $problem) {
                $output->status('fail', 'Problem', $problem);
            }

            return $migrator->verify() === [] ? 0 : 1;
        }

        $done = $migrator->migrate(static fn (string $version) => $output->line("Applying {$version} ..."));
        $output->success($done === [] ? 'Database is up to date.' : 'Applied ' . count($done) . ' migration(s).');

        return 0;
    }
}
