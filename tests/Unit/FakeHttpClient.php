<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Core\HttpClient;

/** Records the last request and returns a canned response instead of calling the network. */
final class FakeHttpClient extends HttpClient
{
    /** @var array{method: string, url: string, headers: array<string, string>, body: ?string} */
    public array $last = ['method' => '', 'url' => '', 'headers' => [], 'body' => null];

    public function __construct(private readonly int $status, private readonly string $body)
    {
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 20): array
    {
        $this->last = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

        return ['status' => $this->status, 'body' => $this->body, 'headers' => []];
    }
}
