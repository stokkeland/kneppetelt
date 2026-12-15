<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Cli\Acting;
use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\App;
use Kneppetelt\Core\UserError;
use Kneppetelt\Groups\GroupRepository;
use Kneppetelt\Groups\GroupService;
use Kneppetelt\Users\UserRepository;

/** `group:list`, `group:create`, `group:members`, `group:add-member`, `group:remove-member`. */
final class GroupCommand implements Command
{
    /** @param \Closure(): App $app */
    public function __construct(private readonly \Closure $app)
    {
    }

    public function name(): string
    {
        return 'group';
    }

    public function description(): string
    {
        return 'Groups: group:list, group:create, group:members, group:add-member, group:remove-member';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt group:list [--json]
              php bin/kneppetelt group:create NAME [--description="..."]
              php bin/kneppetelt group:members GROUP [--json]
              php bin/kneppetelt group:add-member GROUP EMAIL [member|manager]
              php bin/kneppetelt group:remove-member GROUP EMAIL

            GROUP is the group's name or ID. A manager looks after the group's members and
            guests; the default is member. What the group may do with files is set per
            space: see space:grant. With --token, group managers may change their own
            group's members; creating groups needs an admin.
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $app = ($this->app)();
        $acting = Acting::resolve($input, $app);
        $repo = $app->services->get(GroupRepository::class);
        $service = $app->services->get(GroupService::class);
        $find = function (string $ref) use ($repo): array {
            $group = $repo->findByUuid($ref) ?? $repo->findByName($ref);

            return Acting::must($group, 'group.error.not_found');
        };

        switch ($input->argument(0, '')) {
            case 'list':
                $rows = $repo->all();
                if ($acting->user !== null && !$acting->user->isAdmin()) {
                    $mine = array_column($repo->managedBy($acting->user->id), 'id');
                    $rows = array_values(array_filter($rows, static fn (array $g): bool => in_array($g['id'], $mine, true)));
                }
                if ($input->flag('json')) {
                    $output->json($rows);
                } else {
                    foreach ($rows as $row) {
                        $output->line(sprintf('%s  %-30s %3d members  %3d spaces', $row['uuid'], $row['name'], $row['members'], $row['spaces']));
                    }
                }

                return 0;

            case 'create':
                $acting->requireWrite();
                $acting->requireAdmin();
                $group = $service->create((string) $input->argument(1, ''), (string) ($input->option('description') ?? ''), $acting->actor);
                $output->success("Group created: {$group['name']} ({$group['uuid']})");

                return 0;

            case 'members':
                $group = $find((string) $input->argument(1, ''));
                if ($acting->user !== null && !$service->canManage($acting->user, $group)) {
                    throw new UserError('files.error.forbidden');
                }
                $rows = $repo->members($group['id']);
                if ($input->flag('json')) {
                    $output->json($rows);
                } else {
                    foreach ($rows as $row) {
                        $output->line(sprintf('%-40s %s', $row['email'], $row['role']));
                    }
                }

                return 0;

            case 'add-member':
                $acting->requireWrite();
                $group = $find((string) $input->argument(1, ''));
                $service->setMember($acting->user, $group, (string) $input->argument(2, ''), (string) $input->argument(3, 'member'), $acting->actor);
                $output->success('Saved.');

                return 0;

            case 'remove-member':
                $acting->requireWrite();
                $group = $find((string) $input->argument(1, ''));
                $email = (string) $input->argument(2, '');
                $user = Acting::must($app->services->get(UserRepository::class)->findByEmail($email), 'group.error.no_such_staff');
                $service->removeMember($acting->user, $group, $user->uuid, $acting->actor);
                $output->success('Removed.');

                return 0;

            default:
                $output->line($this->usage());

                return 2;
        }
    }
}
