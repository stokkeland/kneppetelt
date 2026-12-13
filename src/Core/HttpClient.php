<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Minimal HTTPS client over curl, for provider APIs (Resend, SendGrid, and
 * later Azure and Entra). TLS certificates are always verified.
 *
 * Not final, so tests can replace it with a fake.
 */
class HttpClient
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 20): array
    {
        $method = strtoupper($method);
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'], true)) {
            throw new \InvalidArgumentException("Unsupported HTTP method {$method}.");
        }
        if (!str_starts_with($url, 'https://')) {
            throw new \InvalidArgumentException('Only HTTPS URLs are allowed.');
        }

        $responseHeaders = [];
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_USERAGENT => 'Kneppetelt',
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $result = curl_exec($ch);
        if ($result === false) {
            throw new \RuntimeException('HTTP request failed: ' . curl_error($ch));
        }

        return [
            'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'body' => is_string($result) ? $result : '',
            'headers' => $responseHeaders,
        ];
    }

    /**
     * Sends JSON and decodes a JSON response.
     *
     * @param array<array-key, mixed> $payload
     * @param array<string, string> $headers
     * @return array{status: int, json: array<array-key, mixed>|null, body: string}
     */
    public function json(string $method, string $url, array $payload, array $headers = []): array
    {
        $response = $this->request(
            $method,
            $url,
            $headers + ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
        $decoded = json_decode($response['body'], true);

        return ['status' => $response['status'], 'json' => is_array($decoded) ? $decoded : null, 'body' => $response['body']];
    }
}
