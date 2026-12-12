<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Cli\SystemCheck;
use Kneppetelt\Core\Config;

final class CheckCommand implements Command
{
    public function __construct(private readonly string $root)
    {
    }

    public function name(): string
    {
        return 'check';
    }

    public function description(): string
    {
        return 'Check requirements, configuration, database, and that private files are not downloadable';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage: php bin/kneppetelt check [--skip-http] [--insecure] [--json]

            Checks PHP and its extensions, folder permissions, configuration, the
            database and migrations. Then requests a list of private paths (such as
            /README.md, /config/local.php and /.git/HEAD) from app.base_url and fails
            if any of them can be downloaded.

            Options:
              --skip-http   Do not make HTTP requests (e.g. when this server cannot
                            reach its own public URL)
              --insecure    Do not verify the TLS certificate (self-signed test servers)
              --json        Print results as JSON

            Exit code: 0 when nothing failed, 1 otherwise.
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $results = (new SystemCheck($this->root))->all(
            Config::load($this->root),
            !$input->flag('skip-http'),
            !$input->flag('insecure'),
        );

        self::print($results, $input->flag('json'), $output);

        return SystemCheck::hasFailures($results) ? 1 : 0;
    }

    /** @param list<array{check: string, status: string, message: string}> $results */
    public static function print(array $results, bool $json, Output $output): void
    {
        if ($json) {
            $output->json(['ok' => !SystemCheck::hasFailures($results), 'results' => $results]);

            return;
        }

        foreach ($results as $result) {
            $output->status($result['status'], $result['check'], $result['message']);
        }

        $output->line();
        if (SystemCheck::hasFailures($results)) {
            $output->error('Some checks failed.');
        } else {
            $output->success('All checks passed.');
        }
    }
}
