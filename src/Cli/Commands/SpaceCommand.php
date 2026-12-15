<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Cli\Acting;
use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\App;
use Kneppetelt\Core\UserError;
use Kneppetelt\Files\SpaceRepository;
use Kneppetelt\Files\SpaceService;
use Kneppetelt\Files\UploadService;
use Kneppetelt\Groups\GroupRepository;
use Kneppetelt\Storage\StorageService;

/** `space:list`, `space:create`, `space:grant` and `space:reindex`. */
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
        return 'Spaces: space:list, space:create, space:grant SLUG GROUP ROLE, space:reindex SLUG';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt space:list [--json]
              php bin/kneppetelt space:create SLUG --name="NAME" --storage="STORAGE NAME"
                    [--kind=share|inbox] [--classification=standard|sensitive] [--quota-gb=N] [--root=PATH]
              php bin/kneppetelt space:grant SLUG GROUP ROLE
              php bin/kneppetelt space:expiry SLUG DAYS|never|default [--existing]
              php bin/kneppetelt space:reindex SLUG

            space:grant opens a space to a group, or changes the group's role there. ROLE is
            manager, contributor, sharer, viewer or owned_only. A person in several groups
            has the strongest role.

            space:expiry sets how long new files in the space last: a number of days,
            "never", or "default" (the site setting items.default_expiry_days). With
            --existing it also gives every file already in the space that expiry,
            counted from now: for example `space:expiry archive never --existing`.

            space:reindex compares a space with its folder in the storage: files added
            there are listed (and virus-scanned by cron), missing files go to the trash,
            and files whose size changed are scanned again.
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $app = ($this->app)();
        $acting = Acting::resolve($input, $app);
        $acting->requireAdmin();
        if ($input->argument(0, '') !== 'list') {
            $acting->requireWrite();
        }
        $spaces = $app->services->get(SpaceRepository::class);

        switch ($input->argument(0, '')) {
            case 'list':
                $rows = [];
                foreach ($spaces->all(true) as $space) {
                    $rows[] = [
                        'slug' => $space->slug, 'id' => $space->uuid, 'name' => $space->name, 'kind' => $space->kind,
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
                $stats = $app->services->get(SpaceService::class)->reindex($space, $acting->actor);
                $output->success(sprintf(
                    '%s: %d added, %d missing (moved to trash), %d changed, %d skipped (unsupported names), %d still arriving.',
                    $space->slug,
                    $stats['added'],
                    $stats['removed'],
                    $stats['changed'],
                    $stats['skipped'],
                    $stats['waiting'],
                ));
                foreach ($stats['waiting_names'] as $name) {
                    $output->line("  waiting (changed in the last few minutes, or a temporary name): {$name}");
                }
                foreach ($stats['skipped_names'] as $name) {
                    $output->line("  skipped (name not allowed): {$name}");
                }

                return 0;

            case 'create':
                $storageRef = (string) ($input->option('storage') ?? '');
                $storage = null;
                foreach ($app->services->get(StorageService::class)->all() as $candidate) {
                    if ($candidate['name'] === $storageRef || (string) $candidate['id'] === $storageRef || $candidate['uuid'] === $storageRef) {
                        $storage = $candidate;
                    }
                }
                $slug = (string) $input->argument(1, '');
                $space = $app->services->get(SpaceService::class)->create([
                    'name' => (string) ($input->option('name') ?? $slug), 'slug' => $slug, 'description' => '',
                    'storage_id' => (int) ($storage['id'] ?? 0), 'root_path' => (string) ($input->option('root') ?? ''),
                    'kind' => (string) ($input->option('kind') ?? 'share'),
                    'classification' => (string) ($input->option('classification') ?? 'standard'),
                    'quota_gb' => (string) ($input->option('quota-gb') ?? ''),
                ], $acting->actor);
                $output->success("Space created: {$space->slug}");

                return 0;

            case 'expiry':
                $space = Acting::must($spaces->findBySlug((string) $input->argument(1, '')), 'files.error.not_found');
                $value = strtolower((string) $input->argument(2, ''));
                $days = match (true) {
                    $value === 'never' => '0',
                    $value === 'default' => '',
                    ctype_digit($value) => $value,
                    default => throw new UserError('space.error.expiry'),
                };
                $service = $app->services->get(SpaceService::class);
                $service->update($space, [
                    'name' => $space->name, 'description' => (string) $space->description, 'classification' => $space->classification,
                    'quota_gb' => $space->quotaBytes === null ? '' : (string) round($space->quotaBytes / 1024 ** 3, 4),
                    'reason' => '', 'expiry_days' => $days,
                ], $acting->actor);
                $what = $days === '' ? 'use the site default' : ($days === '0' ? 'never expire' : "expire after {$days} days");
                $output->success("{$space->slug}: new files {$what}.");
                if ($input->flag('existing')) {
                    $effective = $days === '' ? (int) $app->settings->get('items.default_expiry_days', 60) : (int) $days;
                    $count = $service->applyExpiryToExisting($space, $effective, $acting->actor);
                    $output->success("{$count} existing files now " . ($effective === 0 ? 'never expire.' : "expire in {$effective} days."));
                }

                return 0;

            case 'grant':
                $space = Acting::must($spaces->findBySlug((string) $input->argument(1, '')), 'files.error.not_found');
                $groups = $app->services->get(GroupRepository::class);
                $ref = (string) $input->argument(2, '');
                $role = (string) $input->argument(3, '');
                $group = Acting::must($groups->findByUuid($ref) ?? $groups->findByName($ref), 'group.error.not_found');
                $app->services->get(SpaceService::class)->grant($space, $group['uuid'], $role, $acting->actor);
                $output->success("{$group['name']} can now open {$space->slug} as {$role}.");

                return 0;

            default:
                $output->error($this->usage());

                return 2;
        }
    }
}
