<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Integration;

use Kneppetelt\Mail\MailTransport;
use Kneppetelt\Mail\Message;

/** Collects messages instead of sending them. */
final class FakeTransport implements MailTransport
{
    /** @var list<Message> */
    public array $sent = [];

    public function name(): string
    {
        return 'fake';
    }

    public function send(Message $message): string
    {
        $this->sent[] = $message;

        return 'fake-' . count($this->sent);
    }

    public function last(): Message
    {
        return $this->sent[count($this->sent) - 1] ?? throw new \RuntimeException('No email was sent.');
    }
}
