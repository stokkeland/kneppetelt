<?php

declare(strict_types=1);

namespace Kneppetelt\Mail\Transports;

use Kneppetelt\Core\HttpClient;
use Kneppetelt\Mail\Message;
use Kneppetelt\Mail\MailException;
use Kneppetelt\Mail\MailTransport;

/**
 * Sends through Resend (https://resend.com/docs/api-reference/emails/send-email).
 *
 * Keep click tracking OFF for the sending domain in the Resend dashboard:
 * tracking rewrites links, which would pass share tokens through Resend.
 */
final class ResendTransport implements MailTransport
{
    public const ENDPOINT = 'https://api.resend.com/emails';

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $apiKey,
    ) {
        if ($apiKey === '') {
            throw new MailException('Resend API key is not set (setting mail.resend_api_key).', true);
        }
    }

    public function name(): string
    {
        return 'resend';
    }

    public function send(Message $message): ?string
    {
        try {
            $response = $this->http->json('POST', self::ENDPOINT, self::payload($message), [
                'Authorization' => 'Bearer ' . $this->apiKey,
            ]);
        } catch (\RuntimeException $e) {
            throw new MailException('Resend: ' . $e->getMessage());
        }

        if ($response['status'] >= 200 && $response['status'] < 300) {
            $id = $response['json']['id'] ?? null;

            return is_string($id) ? $id : null;
        }

        $error = $response['json']['message'] ?? mb_substr($response['body'], 0, 300);
        throw new MailException(
            "Resend HTTP {$response['status']}: " . (is_string($error) ? $error : 'unknown error'),
            $response['status'] >= 400 && $response['status'] < 500 && $response['status'] !== 429,
        );
    }

    /** @return array<string, mixed> */
    public static function payload(Message $message): array
    {
        return [
            'from' => Message::address($message->fromEmail, $message->fromName),
            'to' => [Message::address($message->toEmail, $message->toName)],
            'subject' => $message->subject,
            'text' => $message->text,
            'html' => $message->html,
        ];
    }
}
