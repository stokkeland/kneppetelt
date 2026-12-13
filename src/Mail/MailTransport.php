<?php

declare(strict_types=1);

namespace Kneppetelt\Mail;

/**
 * Sends one message through a provider.
 *
 * Throws {@see MailException}: `permanent` errors (a bad address or a rejected
 * key) are not retried; temporary ones (network trouble, provider outage, rate
 * limit) are retried by the queue.
 */
interface MailTransport
{
    /** A short id for logs and the queue, e.g. "resend". */
    public function name(): string;

    /** Sends the message and returns the provider's message id, if it gives one. */
    public function send(Message $message): ?string;
}
