<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Cli\Acting;
use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Cli\SpacePath;
use Kneppetelt\Core\App;
use Kneppetelt\Core\UserError;
use Kneppetelt\Sharing\LinkService;

/** `share:create`, `share:list`, `share:revoke`, as the token's owner. */
final class ShareCommand implements Command
{
    /** @param \Closure(): App $app */
    public function __construct(private readonly \Closure $app)
    {
    }

    public function name(): string
    {
        return 'share';
    }

    public function description(): string
    {
        return 'Share links (needs --token): share:create, share:list, share:revoke ID';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt share:create SPACE/PATH [SPACE/PATH ...] --mode=token|guest|public
                    --title="TITLE" [--emails="a@x.com, b@y.com"] [--users="guest@x.com"]
                    [--message="..."] [--days=N] [--max-total=N] [--max-per-recipient=N]
                    [--passphrase="..."] [--verify-email] [--notify] [--json] --token=...
              php bin/kneppetelt share:list [--all] [--json] --token=...
              php bin/kneppetelt share:revoke ID --token=...

            The same rules apply as on the Share page: sensitive files can only be
            shared with people who sign in (--mode=guest), and with shorter limits.
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $app = ($this->app)();
        $acting = Acting::resolve($input, $app);
        $user = $acting->requireUser();
        $links = $app->services->get(LinkService::class);

        switch ($input->argument(0, '')) {
            case 'create':
                $acting->requireWrite();
                $items = [];
                foreach (array_slice($input->arguments, 1) as $ref) {
                    [, $item] = SpacePath::resolve($app, (string) $ref);
                    $items[] = Acting::must($item, 'share.error.files_only');
                }
                $o = static fn (string $k): string => (string) ($input->option($k) ?? '');
                $result = $links->create($user, $items, [
                    'mode' => $o('mode') === '' ? 'token' : $o('mode'), 'title' => $o('title'), 'message' => $o('message'),
                    'expires_days' => $o('days'), 'max_total' => $o('max-total'), 'max_per_window' => '', 'window_hours' => '',
                    'max_per_recipient' => $o('max-per-recipient'), 'verify_email' => $input->flag('verify-email'),
                    'passphrase' => $o('passphrase'), 'notify' => $input->flag('notify'), 'emails' => $o('emails'),
                    'recipient_list' => '', 'users' => $o('users'), 'guest_lists' => [],
                ], $acting->actor);
                $data = ['id' => $result['link']->uuid, 'expires_at' => $result['link']->expiresAt, 'public_url' => $result['publicUrl']];
                if ($input->flag('json')) {
                    $output->json($data);
                } else {
                    $output->success("Link created: {$data['id']}, until {$data['expires_at']} UTC");
                    if ($data['public_url'] !== null) {
                        $output->line($data['public_url']);
                    }
                }

                return 0;

            case 'list':
                $rows = [];
                foreach ($links->listFor($user, $input->flag('all')) as $row) {
                    $rows[] = [
                        'id' => $row['link']->uuid, 'title' => $row['link']->title, 'mode' => $row['link']->mode,
                        'state' => $row['link']->endState() ?? 'live', 'expires_at' => $row['link']->expiresAt,
                        'recipients' => $row['recipients'], 'downloads' => $row['downloads'], 'creator' => $row['creator'],
                    ];
                }
                if ($input->flag('json')) {
                    $output->json($rows);
                } else {
                    foreach ($rows as $row) {
                        $output->line(sprintf(
                            '%s  %-6s %-12s %3d dl  %s',
                            $row['id'],
                            $row['mode'],
                            $row['state'],
                            $row['downloads'],
                            $row['title'],
                        ));
                    }
                }

                return 0;

            case 'revoke':
                $acting->requireWrite();
                $link = $links->findByUuid((string) $input->argument(1, ''));
                if ($link === null || !$links->canManage($user, $link)) {
                    throw new UserError('files.error.not_found');
                }
                $links->revoke($user, $link, $acting->actor);
                $output->success('Link stopped.');

                return 0;

            default:
                $output->line($this->usage());

                return 2;
        }
    }
}
