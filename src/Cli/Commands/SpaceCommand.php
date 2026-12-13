<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\App;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Files\SpaceService;
use Kneppetelt\Files\UploadService;

/** `space:list` and `space:reindex SLUG`. */
final class SpaceCommand implements Command
{
    /** @param \Closure(): App $app */
    public function __construct(private readonly \Closure $app)
    {
    }

    public function name(): string
    {
        return 'space';
    }

    public function description(): string
    {
        return 'Spaces: space:list, space:reindex SLUG (re-read files changed directly in the storage)';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt space:list [--json]
              php bin/kneppetelt space:reindex SLUG

            space:reindex compares a space with its folder in the storage: files added
            there are listed (and virus-scanned by cron), missing files go to the trash,
            and files whose size changed are scanned again.
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $app = ($this->app)();
        $spaces = $app->services->get(SpaceRepository::class);

        switch ($input->argument(0, '')) {
            case 'list':
                $rows = [];
                foreach ($spaces->all(true) as $space) {
                    $rows[] = [
                        'slug' => $space->slug, 'name' => $space->name, 'kind' => $space->kind,
                        'classification' => $space->classification, 'used_bytes' => $spaces->usedBytes($space),
                        'quota_bytes' => $space->quotaBytes, 'archived' => $space->archivedAt !== null,
                    ];
                }
                if ($input->flag('json')) {
                    $output->json($rows);
                } else {
                    foreach ($rows as $row) {
                        $output->line(sprintf(
                            '%-24s %-6s %-9s %10s / %-10s %s',
                            $row['slug'],
                            $row['kind'],
                            $row['classification'],
                            UploadService::formatBytes($row['used_bytes']),
                            $row['quota_bytes'] === null ? 'no limit' : UploadService::formatBytes($row['quota_bytes']),
                            $row['archived'] ? 'ARCHIVED' : '',
                        ));
                    }
                }

                return 0;

            case 'reindex':
                $space = $spaces->findBySlug((string) $input->argument(1, ''));
                if ($space === null) {
                    $output->error('No such space. Run space:list.');

                    return 1;
                }
                $stats = $app->services->get(SpaceService::class)->reindex($space, Actor::cli());
                $output->success(sprintf(
                    '%s: %d added, %d missing (moved to trash), %d changed, %d skipped (unsupported names).',
                    $space->slug,
                    $stats['added'],
                    $stats['removed'],
                    $stats['changed'],
                    $stats['skipped'],
                ));

                return 0;

            default:
                $output->error($this->usage());

                return 2;
        }
    }
}
