<?php

declare(strict_types=1);

namespace Kneppetelt\Cli;

/**
 * A `bin/kneppetelt` command.
 *
 * System commands are run by someone at the server: running them as the web
 * user is the credential. Admin and staff actions can act as a person with a
 * personal API token (see Acting and docs/cli.md).
 */
interface Command
{
    public function name(): string;

    /** One line, shown by `bin/kneppetelt help`. */
    public function description(): string;

    /** Usage text shown by `bin/kneppetelt help <command>`. */
    public function usage(): string;

    /** Returns the process exit code: 0 for success. */
    public function run(Input $input, Output $output): int;
}
