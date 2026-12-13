<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Stops handling a request and answers with an error page (status set) or a
 * redirect (location set). Thrown by guards such as {@see App::requireUser()}.
 */
final class HttpException extends \RuntimeException
{
    private function __construct(public readonly int $status, public readonly ?string $location = null)
    {
        parent::__construct("HTTP {$status}");
    }

    public static function status(int $status): self
    {
        return new self($status);
    }

    /** $location is a full path from Url::to(). */
    public static function redirect(string $location): self
    {
        return new self(303, $location);
    }
}
