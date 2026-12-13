<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Mail\MailException;
use Kneppetelt\Mail\Message;
use Kneppetelt\Mail\Transports\ResendTransport;
use Kneppetelt\Mail\Transports\SendGridTransport;
use PHPUnit\Framework\TestCase;

final class MailTransportTest extends TestCase
{
    private function message(): Message
    {
        return new Message('kim@example.test', 'Kim "K" Lee', 'files@example.test', 'Example Co', 'Subject', 'Text', '<p>Html</p>');
    }

    private function http(int $status, string $body): FakeHttpClient
    {
        return new FakeHttpClient($status, $body);
    }

    public function testAddressQuotesNames(): void
    {
        $this->assertSame('"Kim \"K\" Lee" <kim@example.test>', Message::address('kim@example.test', 'Kim "K" Lee'));
        $this->assertSame('kim@example.test', Message::address('kim@example.test', null));
    }

    public function testResendSendsJsonWithBearerKey(): void
    {
        $http = $this->http(200, '{"id":"abc-123"}');
        $id = (new ResendTransport($http, 're_key'))->send($this->message());

        $this->assertSame('abc-123', $id);
        $this->assertSame(ResendTransport::ENDPOINT, $http->last['url']);
        $this->assertSame('Bearer re_key', $http->last['headers']['Authorization'] ?? null);
        $payload = json_decode((string) $http->last['body'], true);
        $this->assertIsArray($payload);
        $this->assertSame(['"Kim \"K\" Lee" <kim@example.test>'], $payload['to']);
        $this->assertSame('"Example Co" <files@example.test>', $payload['from']);
    }

    public function testSendGridSwitchesOffTracking(): void
    {
        $payload = SendGridTransport::payload($this->message());

        $this->assertFalse($payload['tracking_settings']['click_tracking']['enable']);
        $this->assertFalse($payload['tracking_settings']['open_tracking']['enable']);
        $this->assertSame('text/plain', $payload['content'][0]['type']);
    }

    public function testClientErrorsArePermanentAndServerErrorsTemporary(): void
    {
        try {
            (new SendGridTransport($this->http(403, '{"errors":[{"message":"bad key"}]}'), 'k'))->send($this->message());
            $this->fail('Expected MailException');
        } catch (MailException $e) {
            $this->assertTrue($e->permanent);
            $this->assertStringContainsString('bad key', $e->getMessage());
        }

        foreach ([429, 500, 503] as $status) {
            try {
                (new ResendTransport($this->http($status, '{"message":"busy"}'), 'k'))->send($this->message());
                $this->fail('Expected MailException');
            } catch (MailException $e) {
                $this->assertFalse($e->permanent, "HTTP {$status} should be retried");
            }
        }
    }

    public function testMissingKeyIsPermanentError(): void
    {
        $this->expectException(MailException::class);
        new ResendTransport($this->http(200, ''), '');
    }
}
