<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\Version;

/** `version`: which release this is. */
final class VersionCommand implements Command
{
    public function name(): string
    {
        return 'version';
    }

    public function description(): string
    {
        return 'Show the version of Kneppetelt';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage: php bin/kneppetelt version [--json]

            Shows the version of the installed code. See CHANGELOG.md for what is in it.
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        if ($input->flag('json')) {
            $output->json(['version' => Version::NUMBER]);
        } else {
            $output->line('Kneppetelt ' . Version::NUMBER);
        }

        return 0;
    }
}
