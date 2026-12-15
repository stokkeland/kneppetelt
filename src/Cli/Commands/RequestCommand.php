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
use Kneppetelt\Receiving\ReceivingService;

/** `request:create`, `request:list`, `request:close`, as the token's owner. */
final class RequestCommand implements Command
{
    /** @param \Closure(): App $app */
    public function __construct(private readonly \Closure $app)
    {
    }

    public function name(): string
    {
        return 'request';
    }

    public function description(): string
    {
        return 'Upload requests (needs --token): request:create, request:list, request:close ID';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt request:create INBOX --mode=token|guest|public --title="TITLE"
                    [--emails="a@x.com"] [--users="guest@x.com"] [--message="..."] [--days=N]
                    [--max-files=N] [--max-file-mb=N] [--max-total-mb=N] [--extensions="pdf,docx"]
                    [--verify-email] [--json] --token=...
              php bin/kneppetelt request:list [--all] [--json] --token=...
              php bin/kneppetelt request:close ID --token=...

            INBOX is the inbox space's short name (slug). With --verify-email, email
            recipients must confirm a code sent to their address before uploading.
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $app = ($this->app)();
        $acting = Acting::resolve($input, $app);
        $user = $acting->requireUser();
        $service = $app->services->get(ReceivingService::class);

        switch ($input->argument(0, '')) {
            case 'create':
                $acting->requireWrite();
                $slug = (string) $input->argument(1, '');
                $space = Acting::must($app->services->get(SpaceRepository::class)->findBySlug($slug), 'request.error.inbox');
                $o = static fn (string $k): string => (string) ($input->option($k) ?? '');
                $result = $service->create($user, [
                    'space' => $space->uuid, 'mode' => $o('mode') === '' ? 'token' : $o('mode'), 'title' => $o('title'),
                    'message' => $o('message'), 'expires_days' => $o('days'), 'max_files' => $o('max-files'),
                    'max_total_mb' => $o('max-total-mb'), 'max_file_mb' => $o('max-file-mb'), 'extensions' => $o('extensions'),
                    'emails' => $o('emails'), 'users' => $o('users'), 'verify_email' => $input->flag('verify-email'),
                ], $acting->actor);
                $data = ['id' => $result['request']->uuid, 'expires_at' => $result['request']->expiresAt, 'public_url' => $result['publicUrl']];
                if ($input->flag('json')) {
                    $output->json($data);
                } else {
                    $output->success("Request created: {$data['id']}, open until {$data['expires_at']} UTC");
                    if ($data['public_url'] !== null) {
                        $output->line($data['public_url']);
                    }
                }

                return 0;

            case 'list':
                $rows = [];
                foreach ($service->listFor($user, $input->flag('all')) as $row) {
                    $rows[] = [
                        'id' => $row['request']->uuid, 'title' => $row['request']->title, 'mode' => $row['request']->mode,
                        'state' => $row['request']->endState() ?? 'open', 'expires_at' => $row['request']->expiresAt,
                        'files' => $row['files'], 'space' => $row['space'],
                    ];
                }
                if ($input->flag('json')) {
                    $output->json($rows);
                } else {
                    foreach ($rows as $row) {
                        $output->line(sprintf('%s  %-6s %-8s %3d files  %s', $row['id'], $row['mode'], $row['state'], $row['files'], $row['title']));
                    }
                }

                return 0;

            case 'close':
                $acting->requireWrite();
                $request = $service->findByUuid((string) $input->argument(1, ''));
                if ($request === null || !$service->canManage($user, $request)) {
                    throw new UserError('files.error.not_found');
                }
                $service->close($user, $request, $acting->actor);
                $output->success('Request closed.');

                return 0;

            default:
                $output->line($this->usage());

                return 2;
        }
    }
}
