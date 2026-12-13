<?php

declare(strict_types=1);

namespace Kneppetelt\Cli\Commands;

use Kneppetelt\Audit\Actor;
use Kneppetelt\Audit\AuditLog;
use Kneppetelt\Cli\Command;
use Kneppetelt\Cli\Input;
use Kneppetelt\Cli\Output;
use Kneppetelt\Core\App;
use Kneppetelt\Mail\Mailer;

/** `mail:test` and `mail:send`. */
final class MailCommand implements Command
{
    /** @param \Closure(): App $app */
    public function __construct(private readonly \Closure $app)
    {
    }

    public function name(): string
    {
        return 'mail';
    }

    public function description(): string
    {
        return 'Email: mail:test --to=EMAIL, mail:send (send the queue now)';
    }

    public function usage(): string
    {
        return <<<'TXT'
            Usage:
              php bin/kneppetelt mail:test --to=EMAIL   Send a test email with the current driver
              php bin/kneppetelt mail:send              Send due queued emails now (cron does this every minute)
            TXT;
    }

    public function run(Input $input, Output $output): int
    {
        $app = ($this->app)();
        $mailer = $app->services->get(Mailer::class);

        switch ($input->argument(0, '')) {
            case 'test':
                $to = (string) $input->option('to', '');
                if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
                    $output->error('Give a valid address: --to=you@example.com');

                    return 2;
                }
                $driver = (string) $app->settings->get('mail.driver', 'log');
                $sent = $mailer->sendNow($to, null, 'test', ['driver' => $driver]);
                $app->services->get(AuditLog::class)->record(Actor::cli(), 'mail.test', null, null, ['sent' => $sent, 'driver' => $driver]);
                if ($sent) {
                    $output->success("Test email sent to {$to} with driver '{$driver}'.");

                    return 0;
                }
                $error = $app->db?->fetchValue('SELECT last_error FROM mail_queue ORDER BY id DESC LIMIT 1');
                $output->error('Sending failed: ' . (is_string($error) ? $error : 'unknown error'));

                return 1;

            case 'send':
                $stats = $mailer->processQueue(500);
                $output->line("{$stats['sent']} sent, {$stats['retry']} will be retried, {$stats['failed']} failed.");

                return 0;

            default:
                $output->error($this->usage());

                return 2;
        }
    }
}
