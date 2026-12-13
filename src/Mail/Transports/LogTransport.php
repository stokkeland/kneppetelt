<?php

declare(strict_types=1);

namespace Kneppetelt\Mail\Transports;

use Kneppetelt\Mail\Message;
use Kneppetelt\Mail\MailException;
use Kneppetelt\Mail\MailTransport;

/**
 * Development driver: writes emails to var/log/mail.log instead of sending
 * them. The file contains login codes and links, so never use this driver on a
 * server that real users log in to. `bin/kneppetelt check` warns about it.
 */
final class LogTransport implements MailTransport
{
    public function __construct(private readonly string $file)
    {
    }

    public function name(): string
    {
        return 'log';
    }

    public function send(Message $message): string
    {
        $id = 'log-' . bin2hex(random_bytes(6));
        $entry = sprintf(
            "==== %s %s ====\nFrom: %s\nTo: %s\nSubject: %s\n\n%s\n\n",
            gmdate('Y-m-d H:i:s'),
            $id,
            Message::address($message->fromEmail, $message->fromName),
            Message::address($message->toEmail, $message->toName),
            $message->subject,
            $message->text,
        );

        $old = umask(0o077);
        $ok = file_put_contents($this->file, $entry, FILE_APPEND | LOCK_EX);
        umask($old);
        if ($ok === false) {
            throw new MailException("Cannot write {$this->file}");
        }

        return $id;
    }
}
