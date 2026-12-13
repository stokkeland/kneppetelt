<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Auth\ApiTokenService;
use Kneppetelt\Cli\Acting;
use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\App;
use Kneppetelt\Core\UserError;
use Kneppetelt\Users\UserRepository;

/** `token:create`, `token:list`, `token:revoke`: personal API tokens. */
final class TokenCommand implements Command
{
    /** @param \Closure(): App $app */
    public function __construct(private readonly \Closure $app)
    {
    }

    public function name(): string
    {
        return 'token';
    }

    public function description(): string
    {
        return 'Personal API tokens: token:create EMAIL, token:list [EMAIL], token:revoke ID';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt token:create EMAIL --name="NAME" [--scope=write|read] [--days=90] [--json]
              php bin/kneppetelt token:list [EMAIL] [--json]
              php bin/kneppetelt token:revoke ID

            A token acts as its owner, with the owner's current rights. Give it to
            other commands with --token=... or the KNEPPETELT_TOKEN environment
            variable, or to /api as "Authorization: Bearer ...". The token is shown
            once. People can also make their own tokens on their Account page.

            Without --token these commands run as the local system (any user's
            tokens). With an admin's token they can manage anyone's tokens; with
            anyone else's, only their own.
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $app = ($this->app)();
        $acting = Acting::resolve($input, $app);
        $tokens = $app->services->get(ApiTokenService::class);
        $users = $app->services->get(UserRepository::class);

        switch ($input->argument(0, '')) {
            case 'create':
                $acting->requireWrite();
                $acting->requireAdmin();
                $owner = Acting::must($users->findByEmail((string) $input->argument(1, '')), 'user.error.not_found');
                $created = $tokens->create(
                    $owner,
                    (string) ($input->option('name') ?? 'Command line'),
                    (string) ($input->option('scope') ?? 'write'),
                    (int) ($input->option('days') ?? 90),
                    $acting->actor,
                );
                if ($input->flag('json')) {
                    $output->json($created);
                } else {
                    $output->success("Token for {$owner->email}, valid until {$created['expires_at']} UTC (shown only now):");
                    $output->line($created['token']);
                }

                return 0;

            case 'list':
                $email = $input->argument(1);
                $owner = $email === null ? $acting->user : $users->findByEmail($email);
                if ($owner === null) {
                    throw new UserError($email === null ? 'cli.error.email_needed' : 'user.error.not_found');
                }
                if ($acting->user !== null && $owner->id !== $acting->user->id) {
                    $acting->requireAdmin();
                }
                $rows = $tokens->liveFor($owner->id);
                if ($input->flag('json')) {
                    $output->json($rows);
                } else {
                    foreach ($rows as $row) {
                        $output->line(sprintf(
                            '%s  %-5s  until %s  last used %s  %s',
                            $row['uuid'],
                            $row['scope'],
                            $row['expires_at'],
                            $row['last_used_at'] ?? 'never',
                            $row['name'],
                        ));
                    }
                }

                return 0;

            case 'revoke':
                $acting->requireWrite();
                $tokens->revoke($acting->user, (string) $input->argument(1, ''), $acting->actor);
                $output->success('Token revoked.');

                return 0;

            default:
                $output->line($this->usage());

                return 2;
        }
    }
}
