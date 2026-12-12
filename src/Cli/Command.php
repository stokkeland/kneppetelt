<?php

declare(strict_types=1);

namespace Kneppetelt\Cli;

/**
 * A `bin/kneppetelt` command.
 *
 * Phase 0 commands are local system commands: running them as the web user on
 * the server is the credential. Admin and staff actions (phase 6) will
 * authenticate with a personal API token instead.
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
