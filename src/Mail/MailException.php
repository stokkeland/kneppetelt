<?php

declare(strict_types=1);

namespace Kneppetelt\Mail;

final class MailException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $permanent = false)
    {
        parent::__construct($message);
    }
}
