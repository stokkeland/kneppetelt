<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\App;
use Kneppetelt\Cron\Scheduler;

/** `cron` (run due tasks), `cron:run TASK`, `cron:list`. */
final class CronCommand implements Command
{
    /** @param \Closure(): App $app */
    public function __construct(private readonly \Closure $app)
    {
    }

    public function name(): string
    {
        return 'cron';
    }

    public function description(): string
    {
        return 'Maintenance tasks: run from crontab every minute; cron:list, cron:run TASK';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt cron              Run every task that is due (quiet unless something fails)
              php bin/kneppetelt cron:list         Show tasks, schedules and last results
              php bin/kneppetelt cron:run TASK     Run one task now

            Crontab line (as root: `crontab -e -u www-data`, or /etc/cron.d/kneppetelt):
              * * * * * www-data php /var/www/kneppetelt/bin/kneppetelt cron
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $app = ($this->app)();
        if ($app->maintenance->isOn()) {
            // Never touch the database while an upgrade is running.
            return 0;
        }
        $scheduler = $app->services->get(Scheduler::class);
        $action = (string) $input->argument(0, '');

        if ($action === '') {
            $results = $scheduler->runDue($input->flag('all'));
            if ($results === null) {
                return 0; // Another run is still busy.
            }
            $failed = 0;
            foreach ($results as $task => $result) {
                if ($result['status'] !== 'ok') {
                    $failed++;
                    $output->error("{$task}: {$result['message']}");
                } elseif ($input->flag('verbose')) {
                    $output->line("{$task}: {$result['message']}");
                }
            }

            return $failed === 0 ? 0 : 1;
        }

        if ($action === 'list') {
            $state = [];
            foreach ($scheduler->state() as $row) {
                $state[(string) $row['task']] = $row;
            }
            foreach ($scheduler->tasks() as $task => $definition) {
                $last = $state[$task] ?? null;
                $output->line(sprintf(
                    '%-16s every %4d min   last: %-19s %-6s %s',
                    $task,
                    $definition['minutes'],
                    (string) ($last['last_finished_at'] ?? 'never'),
                    (string) ($last['last_status'] ?? ''),
                    (string) ($last['last_message'] ?? ''),
                ));
            }

            return 0;
        }

        if ($action === 'run') {
            $task = (string) $input->argument(1, '');
            if (!isset($scheduler->tasks()[$task])) {
                $output->error("Unknown task '{$task}'. Run cron:list.");

                return 2;
            }
            $result = $scheduler->runTask($task);
            $result['status'] === 'ok' ? $output->success("{$task}: {$result['message']}") : $output->error("{$task}: {$result['message']}");

            return $result['status'] === 'ok' ? 0 : 1;
        }

        $output->error($this->usage());

        return 2;
    }
}
