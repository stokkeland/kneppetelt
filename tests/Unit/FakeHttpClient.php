<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Core\HttpClient;

/** Records the last request and returns a canned response instead of calling the network. */
final class FakeHttpClient extends HttpClient
{
    /**
     * @var array{method: string, url: string, headers: array<string, string>, body: ?string,
     *            fileBody: array{path: string, offset: int, length: int}|null}
     */
    public array $last = ['method' => '', 'url' => '', 'headers' => [], 'body' => null, 'fileBody' => null];

    public function __construct(private readonly int $status, private readonly string $body)
    {
    }

    public function transfer(string $method, string $url, array $headers, string|array|null $body, $sink, int $timeout = 300): array
    {
        $this->last = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => is_string($body) ? $body : null,
            'fileBody' => is_array($body) ? $body : null,
        ];
        if ($sink !== null && $this->status < 300) {
            fwrite($sink, $this->body);

            return ['status' => $this->status, 'body' => '', 'headers' => []];
        }

        return ['status' => $this->status, 'body' => $this->body, 'headers' => []];
    }
}
