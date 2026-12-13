<?php

declare(strict_types=1);

namespace Kneppetelt\Mail;

/** One email, ready to hand to a transport. */
final class Message
{
    public function __construct(
        public readonly string $toEmail,
        public readonly ?string $toName,
        public readonly string $fromEmail,
        public readonly string $fromName,
        public readonly string $subject,
        public readonly string $text,
        public readonly string $html,
    ) {
    }

    /** "Name <email>" with the name quoted, for providers that take a single string. */
    public static function address(string $email, ?string $name): string
    {
        if ($name === null || $name === '') {
            return $email;
        }

        return '"' . addcslashes(str_replace(["\r", "\n"], ' ', $name), '"\\') . '" <' . $email . '>';
    }
}
