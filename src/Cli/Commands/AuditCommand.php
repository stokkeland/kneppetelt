<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\App;

/** `audit:verify` and `audit:tail`. */
final class AuditCommand implements Command
{
    /** @param \Closure(): App $app */
    public function __construct(private readonly \Closure $app)
    {
    }

    public function name(): string
    {
        return 'audit';
    }

    public function description(): string
    {
        return 'Audit log: audit:verify (check the hash chain), audit:tail';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt audit:verify [--json]    Check that no record was changed or deleted
              php bin/kneppetelt audit:tail [--limit=20] [--action=PREFIX]

            audit:verify exits with 1 if the chain is broken: suitable for monitoring.
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $audit = (($this->app)())->services->get(AuditLog::class);

        switch ($input->argument(0, '')) {
            case 'verify':
                $result = $audit->verify();
                $audit->record(Actor::cli(), 'audit.verify', null, null, $result);
                if ($input->flag('json')) {
                    $output->json($result);
                } elseif ($result['ok']) {
                    $output->success("Audit log intact: {$result['rows']} records checked.");
                } else {
                    $output->error('Audit log integrity check FAILED: ' . $result['problem']);
                }

                return $result['ok'] ? 0 : 1;

            case 'tail':
                $limit = max(1, min(500, (int) $input->option('limit', '20')));
                $rows = array_reverse($audit->search(['action' => (string) $input->option('action', '')], $limit)['rows']);
                foreach ($rows as $row) {
                    $output->line(sprintf(
                        '%s  %-28s %-30s %s %s',
                        substr((string) $row['occurred_at'], 0, 19),
                        (string) ($row['actor_label'] ?? $row['actor_type']),
                        (string) $row['action'],
                        (string) ($row['subject_type'] ?? ''),
                        $row['details'] === '{}' ? '' : (string) $row['details'],
                    ));
                }

                return 0;

            default:
                $output->error($this->usage());

                return 2;
        }
    }
}
