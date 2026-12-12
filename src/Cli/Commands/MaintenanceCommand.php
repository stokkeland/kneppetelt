<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\Maintenance;

final class MaintenanceCommand implements Command
{
    public function __construct(private readonly string $root)
    {
    }

    public function name(): string
    {
        return 'maintenance';
    }

    public function description(): string
    {
        return 'Turn maintenance mode on or off, or show its status';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage: php bin/kneppetelt maintenance on|off|status

            While maintenance mode is on, every page answers 503 with a notice.
            `upgrade` turns it on and off for you.
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $maintenance = Maintenance::forRoot($this->root);

        switch ($input->argument(0, 'status')) {
            case 'on':
                $maintenance->enable('manual');
                $output->warn('Maintenance mode is ON.');

                return 0;
            case 'off':
                $maintenance->disable();
                $output->success('Maintenance mode is OFF.');

                return 0;
            case 'status':
                $info = $maintenance->info();
                $output->line($maintenance->isOn()
                    ? 'Maintenance mode is ON since ' . ($info['since'] ?? '?') . ' (' . ($info['reason'] ?? '?') . ').'
                    : 'Maintenance mode is OFF.');

                return 0;
            default:
                $output->error($this->usage());

                return 2;
        }
    }
}
