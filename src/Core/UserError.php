<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * A problem to show the user (bad input, a rule that forbids the action).
 * The message is a lang key; controllers translate it and show it as a flash.
 */
final class UserError extends \RuntimeException
{
    /** @param array<string, string|int> $params */
    public function __construct(public readonly string $key, public readonly array $params = [])
    {
        parent::__construct($key);
    }
}
