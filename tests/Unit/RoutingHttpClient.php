<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Core\HttpClient;

/** Answers each request from a canned response chosen by a URL fragment; records every request. */
final class RoutingHttpClient extends HttpClient
{
    /** @var list<array{method: string, url: string, body: ?string}> */
    public array $requests = [];

    /** @param array<string, array{0: int, 1: string}> $routes URL fragment => [status, body] */
    public function __construct(public array $routes)
    {
    }

    public function transfer(string $method, string $url, array $headers, string|array|null $body, $sink, int $timeout = 300): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'body' => is_string($body) ? $body : null];
        foreach ($this->routes as $fragment => [$status, $response]) {
            if (str_contains($url, $fragment)) {
                return ['status' => $status, 'body' => $response, 'headers' => []];
            }
        }

        return ['status' => 404, 'body' => '', 'headers' => []];
    }
}
