<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Minimal HTTPS client over curl, for provider APIs (Resend, SendGrid, Azure
 * Blob, and later Entra). TLS certificates are always verified.
 *
 * Plain http:// is refused, except to localhost (for local test emulators
 * such as Azurite).
 *
 * Not final, so tests can replace it with a fake.
 */
class HttpClient
{
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'];

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 20): array
    {
        return $this->transfer($method, $url, $headers, $body, null, $timeout);
    }

    /**
     * Like request(), but the request body can come from part of a file and the
     * response body can be streamed into $sink, so large files never sit in memory.
     *
     * When $sink is given, a successful (2xx) response body is written to it and
     * the returned body is ''. Error responses are always returned as a string.
     *
     * @param array<string, string> $headers
     * @param string|array{path: string, offset: int, length: int}|null $body
     * @param resource|null $sink
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public function transfer(string $method, string $url, array $headers, string|array|null $body, $sink, int $timeout = 300): array
    {
        $method = strtoupper($method);
        if (!in_array($method, self::METHODS, true)) {
            throw new \InvalidArgumentException("Unsupported HTTP method {$method}.");
        }
        if (!self::allowedUrl($url)) {
            throw new \InvalidArgumentException('Only HTTPS URLs are allowed (or http to localhost).');
        }

        $status = 0;
        $responseHeaders = [];
        $errorBody = '';
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_USERAGENT => 'Kneppetelt',
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders, &$status): int {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                    $status = (int) $m[1];
                    $responseHeaders = [];
                } else {
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use (&$status, &$errorBody, $sink): int {
                if ($sink !== null && $status >= 200 && $status < 300) {
                    return fwrite($sink, $data) === strlen($data) ? strlen($data) : 0;
                }
                $errorBody .= $data;

                return strlen($data);
            },
        ]);

        $file = null;
        if (is_array($body)) {
            $file = fopen($body['path'], 'rb');
            if ($file === false || fseek($file, $body['offset']) !== 0) {
                throw new \RuntimeException('Cannot read the upload source file.');
            }
            $remaining = $body['length'];
            curl_setopt_array($ch, [
                CURLOPT_UPLOAD => true,
                CURLOPT_INFILESIZE => $body['length'],
                CURLOPT_READFUNCTION => static function ($ch, $fd, int $length) use ($file, &$remaining): string {
                    if ($remaining <= 0) {
                        return '';
                    }
                    $chunk = (string) fread($file, max(1, min($length, $remaining)));
                    $remaining -= strlen($chunk);

                    return $chunk;
                },
            ]);
            // CURLOPT_UPLOAD switches the method to PUT; keep the one asked for.
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        } elseif ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        try {
            if (curl_exec($ch) === false) {
                throw new \RuntimeException('HTTP request failed: ' . curl_error($ch));
            }
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }

        return ['status' => $status, 'body' => $errorBody, 'headers' => $responseHeaders];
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

    public static function allowedUrl(string $url): bool
    {
        if (str_starts_with($url, 'https://')) {
            return true;
        }
        $host = parse_url($url, PHP_URL_HOST);

        return str_starts_with($url, 'http://') && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }
}
