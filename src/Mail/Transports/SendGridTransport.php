<?php

declare(strict_types=1);

namespace Kneppetelt\Mail\Transports;

use Kneppetelt\Core\HttpClient;
use Kneppetelt\Mail\Message;
use Kneppetelt\Mail\MailException;
use Kneppetelt\Mail\MailTransport;

/**
 * Sends through SendGrid (https://www.twilio.com/docs/sendgrid/api-reference/mail-send/mail-send).
 *
 * Click and open tracking are switched off per message: click tracking would
 * rewrite links, passing share tokens through SendGrid's redirect servers.
 */
final class SendGridTransport implements MailTransport
{
    public const ENDPOINT = 'https://api.sendgrid.com/v3/mail/send';

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $apiKey,
    ) {
        if ($apiKey === '') {
            throw new MailException('SendGrid API key is not set (setting mail.sendgrid_api_key).', true);
        }
    }

    public function name(): string
    {
        return 'sendgrid';
    }

    public function send(Message $message): ?string
    {
        try {
            $response = $this->http->json('POST', self::ENDPOINT, self::payload($message), [
                'Authorization' => 'Bearer ' . $this->apiKey,
            ]);
        } catch (\RuntimeException $e) {
            throw new MailException('SendGrid: ' . $e->getMessage());
        }

        if ($response['status'] >= 200 && $response['status'] < 300) {
            return null; // SendGrid returns the id in a header we do not need.
        }

        $errors = $response['json']['errors'] ?? null;
        $error = is_array($errors) && isset($errors[0]['message']) && is_string($errors[0]['message'])
            ? $errors[0]['message']
            : mb_substr($response['body'], 0, 300);
        throw new MailException(
            "SendGrid HTTP {$response['status']}: {$error}",
            $response['status'] >= 400 && $response['status'] < 500 && $response['status'] !== 429,
        );
    }

    /** @return array<string, mixed> */
    public static function payload(Message $message): array
    {
        $to = ['email' => $message->toEmail];
        if ($message->toName !== null && $message->toName !== '') {
            $to['name'] = $message->toName;
        }

        return [
            'personalizations' => [['to' => [$to]]],
            'from' => ['email' => $message->fromEmail, 'name' => $message->fromName],
            'subject' => $message->subject,
            'content' => [
                ['type' => 'text/plain', 'value' => $message->text],
                ['type' => 'text/html', 'value' => $message->html],
            ],
            'tracking_settings' => [
                'click_tracking' => ['enable' => false, 'enable_text' => false],
                'open_tracking' => ['enable' => false],
            ],
        ];
    }
}
