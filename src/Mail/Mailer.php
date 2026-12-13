<?php

declare(strict_types=1);

namespace Kneppetelt\Mail;

use Kneppetelt\Core\Database;
use Kneppetelt\Core\HttpClient;
use Kneppetelt\Core\Logger;
use Kneppetelt\Core\Settings;
use Kneppetelt\Core\Translator;
use Kneppetelt\Core\View;
use Kneppetelt\Mail\Transports\LogTransport;
use Kneppetelt\Mail\Transports\ResendTransport;
use Kneppetelt\Mail\Transports\SendGridTransport;
use Kneppetelt\Modules\ModuleRegistry;

/**
 * Renders, queues and sends email. See docs/plan/05-sharing-and-receiving.md ("Email").
 *
 * Every message goes through the `mail_queue` table. `queue()` leaves it for
 * cron; `sendNow()` also tries to deliver it straight away (login codes).
 * Templates: templates/emails/{name}_text.php and {name}_html.php, subject
 * from lang key `email.{name}.subject`.
 */
final class Mailer
{
    /** Minutes to wait before retry 1, 2, 3...; after the last one the message fails. */
    public const BACKOFF_MINUTES = [1, 5, 15, 60, 240];

    /**
     * Templates whose body holds a secret (login code, password link). Their body
     * is wiped from the queue once sent or finally failed, so the database does
     * not keep usable secrets.
     */
    public const SECRET_TEMPLATES = ['login_code', 'invite', 'password_reset'];

    private ?MailTransport $transport = null;

    public function __construct(
        private readonly Database $db,
        private readonly Settings $settings,
        private readonly View $view,
        private readonly Translator $translator,
        private readonly ModuleRegistry $modules,
        private readonly HttpClient $http,
        private readonly Logger $logger,
        private readonly string $root,
    ) {
    }

    /**
     * Renders and queues a message. Returns the queue id.
     *
     * @param array<string, mixed> $vars template variables; also used for the subject's {placeholders}
     */
    public function queue(string $toEmail, ?string $toName, string $template, array $vars = []): int
    {
        if (filter_var($toEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Invalid recipient address.');
        }
        if (preg_match('/^[a-z0-9_]+$/', $template) !== 1) {
            throw new \InvalidArgumentException("Invalid email template name: {$template}");
        }

        $productName = (string) $this->settings->get('branding.product_name', 'Kneppetelt');
        $vars += ['productName' => $productName, 'recipientName' => $toName];
        $subjectParams = ['product' => $productName];
        foreach ($vars as $name => $value) {
            if (is_scalar($value)) {
                $subjectParams[$name] = (string) $value;
            }
        }

        $subject = str_replace(["\r", "\n"], ' ', $this->translator->get("email.{$template}.subject", $subjectParams));
        $text = $this->view->render("emails/{$template}_text", $vars, null);
        $html = $this->view->render("emails/{$template}_html", $vars + ['subject' => $subject], 'emails/layout_html');

        $this->db->execute(
            'INSERT INTO mail_queue (to_email, to_name, template, subject, body_text, body_html, status, next_attempt_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, \'pending\', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [$toEmail, $toName, $template, $subject, $text, $html],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * Queues a message and tries to deliver it at once. Returns true if it was
     * sent; on failure it stays queued for retry by cron.
     *
     * @param array<string, mixed> $vars
     */
    public function sendNow(string $toEmail, ?string $toName, string $template, array $vars = []): bool
    {
        $id = $this->queue($toEmail, $toName, $template, $vars);

        return $this->deliver($id);
    }

    /**
     * Sends due messages from the queue. Run by cron every minute.
     *
     * @return array{sent: int, failed: int, retry: int}
     */
    public function processQueue(int $limit = 50): array
    {
        // Messages stuck in 'sending' for 10 minutes (a crashed run) are retried.
        $this->db->execute(
            "UPDATE mail_queue SET status = 'pending' WHERE status = 'sending' AND updated_at < UTC_TIMESTAMP() - INTERVAL 10 MINUTE",
        );

        $stats = ['sent' => 0, 'failed' => 0, 'retry' => 0];
        $ids = $this->db->fetchAll(
            "SELECT id FROM mail_queue WHERE status = 'pending' AND next_attempt_at <= UTC_TIMESTAMP() ORDER BY id LIMIT " . max(1, $limit),
        );
        foreach ($ids as $row) {
            match ($this->deliverWithStatus((int) $row['id'])) {
                'sent' => $stats['sent']++,
                'retry' => $stats['retry']++,
                'failed' => $stats['failed']++,
                default => null, // taken by another process
            };
        }

        return $stats;
    }

    /** The transport for the configured driver (setting mail.driver). */
    public function transport(): MailTransport
    {
        if ($this->transport !== null) {
            return $this->transport;
        }

        $driver = (string) $this->settings->get('mail.driver', 'log');
        if (!$this->modules->isEnabled('mail.' . $driver)) {
            throw new MailException("Mail driver '{$driver}' is not enabled (admin: Modules).", true);
        }

        return $this->transport = match ($driver) {
            'log' => new LogTransport($this->root . '/var/log/mail.log'),
            'resend' => new ResendTransport($this->http, (string) $this->settings->get('mail.resend_api_key', '')),
            'sendgrid' => new SendGridTransport($this->http, (string) $this->settings->get('mail.sendgrid_api_key', '')),
            default => throw new MailException("Unknown mail driver '{$driver}'.", true),
        };
    }

    /** Replaces the transport (used by tests). */
    public function useTransport(MailTransport $transport): void
    {
        $this->transport = $transport;
    }

    /** Removes sent and failed messages older than $days. Run by cron. */
    public function purge(int $days = 30): int
    {
        return $this->db->execute(
            "DELETE FROM mail_queue WHERE status IN ('sent', 'failed') AND updated_at < UTC_TIMESTAMP() - INTERVAL ? DAY",
            [$days],
        );
    }

    private function deliver(int $id): bool
    {
        return $this->deliverWithStatus($id) === 'sent';
    }

    /** Attempts one message. Returns 'sent', 'retry', 'failed', or null if another process took it. */
    private function deliverWithStatus(int $id): ?string
    {
        // Claim the row, so two cron runs never send the same message.
        $claimed = $this->db->execute(
            "UPDATE mail_queue SET status = 'sending', attempts = attempts + 1, updated_at = UTC_TIMESTAMP()
             WHERE id = ? AND status = 'pending'",
            [$id],
        );
        if ($claimed !== 1) {
            return null;
        }

        $row = $this->db->fetchOne('SELECT * FROM mail_queue WHERE id = ?', [$id]);
        if ($row === null) {
            return null;
        }

        try {
            $transport = $this->transport();
            $message = new Message(
                (string) $row['to_email'],
                $row['to_name'] === null ? null : (string) $row['to_name'],
                // The log driver sends nothing, so it needs no real sender address.
                (string) $this->settings->get('mail.from_email', '') ?: ($transport->name() === 'log' ? 'noreply@localhost' : ''),
                (string) $this->settings->get('mail.from_name', 'Kneppetelt'),
                (string) $row['subject'],
                (string) $row['body_text'],
                (string) $row['body_html'],
            );
            if ($message->fromEmail === '') {
                throw new MailException('Sender address is not set (setting mail.from_email).', true);
            }

            $providerId = $transport->send($message);
            $this->db->execute(
                "UPDATE mail_queue SET status = 'sent', provider = ?, provider_message_id = ?, last_error = NULL,
                    sent_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?",
                [$transport->name(), $providerId, $id],
            );

            $this->wipeSecretBody($id, (string) $row['template']);

            return 'sent';
        } catch (MailException $e) {
            return $this->failed($id, (int) $row['attempts'], $e->getMessage(), $e->permanent);
        } catch (\Throwable $e) {
            return $this->failed($id, (int) $row['attempts'], $e->getMessage(), false);
        }
    }

    private function wipeSecretBody(int $id, string $template): void
    {
        if (in_array($template, self::SECRET_TEMPLATES, true)) {
            $this->db->execute(
                "UPDATE mail_queue SET body_text = '[removed after sending]', body_html = '[removed after sending]' WHERE id = ?",
                [$id],
            );
        }
    }

    private function failed(int $id, int $attempts, string $error, bool $permanent): string
    {
        $final = $permanent || $attempts > count(self::BACKOFF_MINUTES);
        $delay = self::BACKOFF_MINUTES[min($attempts, count(self::BACKOFF_MINUTES)) - 1] ?? 1;
        $this->db->execute(
            'UPDATE mail_queue SET status = ?, last_error = ?, next_attempt_at = UTC_TIMESTAMP() + INTERVAL ? MINUTE,
                updated_at = UTC_TIMESTAMP() WHERE id = ?',
            [$final ? 'failed' : 'pending', mb_substr($error, 0, 1000), $delay, $id],
        );
        $this->logger->warning('Email delivery failed', ['queue_id' => $id, 'attempt' => $attempts, 'final' => $final, 'error' => $error]);
        if ($final) {
            $template = (string) $this->db->fetchValue('SELECT template FROM mail_queue WHERE id = ?', [$id]);
            $this->wipeSecretBody($id, $template);
        }

        return $final ? 'failed' : 'retry';
    }
}
