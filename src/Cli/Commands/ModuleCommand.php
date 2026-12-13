<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Cli\Acting;
use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\App;
use Kneppetelt\Core\UserError;
use Kneppetelt\Modules\ModuleRegistry;

/** `module:list`, `module:enable ID`, `module:disable ID`. */
final class ModuleCommand implements Command
{
    /** @param \Closure(): App $app */
    public function __construct(private readonly \Closure $app)
    {
    }

    public function name(): string
    {
        return 'module';
    }

    public function description(): string
    {
        return 'Modules: module:list, module:enable ID, module:disable ID';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt module:list [--json]
              php bin/kneppetelt module:enable ID
              php bin/kneppetelt module:disable ID

            Modules listed in config/local.php under modules.disabled stay off
            whatever is set here.
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $app = ($this->app)();
        $acting = Acting::resolve($input, $app);
        $acting->requireAdmin();
        $modules = $app->services->get(ModuleRegistry::class);
        $action = (string) $input->argument(0, '');

        if ($action === 'list') {
            $rows = [];
            foreach (ModuleRegistry::MODULES as $id => $module) {
                $rows[] = [
                    'id' => $id, 'kind' => $module['kind'],
                    'enabled' => $modules->isEnabled($id), 'locked' => $modules->isHardDisabled($id),
                ];
            }
            if ($input->flag('json')) {
                $output->json($rows);
            } else {
                foreach ($rows as $row) {
                    $state = ($row['enabled'] ? 'on' : 'off') . ($row['locked'] ? ' (off in config)' : '');
                    $output->line(sprintf('%-22s %-8s %s', $row['id'], $row['kind'], $state));
                }
            }

            return 0;
        }
        if (!in_array($action, ['enable', 'disable'], true)) {
            $output->line($this->usage());

            return 2;
        }

        $acting->requireWrite();
        $error = $modules->setEnabled(
            (string) $input->argument(1, ''),
            $action === 'enable',
            $acting->actor,
            (string) $app->settings->get('mail.driver', 'log'),
        );
        if ($error !== null) {
            throw new UserError($error);
        }
        $output->success('Saved.');

        return 0;
    }
}
