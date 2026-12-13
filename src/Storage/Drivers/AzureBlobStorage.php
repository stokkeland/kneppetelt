<?php

declare(strict_types=1);

namespace Kneppetelt\Storage\Drivers;

use Kneppetelt\Core\HttpClient;
use Kneppetelt\Storage\StorageDriver;
use Kneppetelt\Storage\StorageException;
use Kneppetelt\Storage\StorageKey;

/**
 * Files in an Azure Blob Storage container, through the REST API with Shared
 * Key authorization (the official PHP SDK is retired).
 *
 * The browser never talks to Azure: every byte passes through this app, and
 * no blob URL or SAS token is ever sent to a client.
 *
 * Azure has no real folders. Folders exist in the database only; a folder's
 * blobs share its name as a prefix.
 *
 * Reference: https://learn.microsoft.com/rest/api/storageservices/blob-service-rest-api
 */
final class AzureBlobStorage implements StorageDriver
{
    public const API_VERSION = '2023-11-03';

    /** Files up to this size go up in one request; larger ones in blocks. */
    public const SINGLE_PUT_MAX = 64 * 1024 * 1024;
    public const BLOCK_SIZE = 32 * 1024 * 1024;

    private readonly string $endpoint;

    /**
     * @param string $accountKey base64 key from the storage account's "Access keys"
     * @param string|null $endpoint override, e.g. "http://127.0.0.1:10000/devstoreaccount1" for Azurite
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly string $account,
        private readonly string $accountKey,
        private readonly string $container,
        ?string $endpoint = null,
    ) {
        if (preg_match('/^[a-z0-9]{3,24}$/', $account) !== 1) {
            throw new StorageException('Azure storage account name is invalid.');
        }
        if (preg_match('/^[a-z0-9](?!.*--)[a-z0-9-]{1,61}[a-z0-9]$/', $container) !== 1) {
            throw new StorageException('Azure container name is invalid.');
        }
        if (base64_decode($accountKey, true) === false) {
            throw new StorageException('Azure account key is not valid base64.');
        }
        $this->endpoint = rtrim($endpoint ?? "https://{$account}.blob.core.windows.net", '/');
    }

    public function check(): void
    {
        $response = $this->call('GET', null, ['restype' => 'container', 'comp' => 'list', 'maxresults' => '1']);
        if ($response['status'] !== 200) {
            throw new StorageException('Azure: ' . self::error($response));
        }
    }

    public function putFile(string $key, string $sourcePath): void
    {
        $size = filesize($sourcePath);
        if ($size === false) {
            throw new StorageException('Cannot read the file to upload.');
        }

        if ($size <= self::SINGLE_PUT_MAX) {
            $response = $this->call('PUT', $key, [], [
                'x-ms-blob-type' => 'BlockBlob',
                'Content-Type' => 'application/octet-stream',
            ], ['path' => $sourcePath, 'offset' => 0, 'length' => $size]);
            $this->expect($response, 201, "upload {$key}");

            return;
        }

        // Large file: upload blocks, then commit the list.
        $ids = [];
        for ($offset = 0, $n = 0; $offset < $size; $offset += self::BLOCK_SIZE, $n++) {
            $id = base64_encode(sprintf('block-%08d', $n));
            $length = (int) min(self::BLOCK_SIZE, $size - $offset);
            $response = $this->call('PUT', $key, ['comp' => 'block', 'blockid' => $id], [
                'Content-Type' => 'application/octet-stream',
            ], ['path' => $sourcePath, 'offset' => $offset, 'length' => $length]);
            $this->expect($response, 201, "upload block {$n} of {$key}");
            $ids[] = $id;
        }

        $xml = '<?xml version="1.0" encoding="utf-8"?><BlockList>';
        foreach ($ids as $id) {
            $xml .= '<Latest>' . $id . '</Latest>';
        }
        $xml .= '</BlockList>';
        $response = $this->call('PUT', $key, ['comp' => 'blocklist'], ['Content-Type' => 'application/xml'], $xml);
        $this->expect($response, 201, "commit {$key}");
    }

    public function readTo(string $key, $out, int $offset = 0, ?int $length = null): void
    {
        $headers = [];
        if ($offset > 0 || $length !== null) {
            $headers['x-ms-range'] = 'bytes=' . $offset . '-' . ($length === null ? '' : $offset + $length - 1);
        }
        $response = $this->call('GET', $key, [], $headers, null, $out);
        if ($response['status'] !== 200 && $response['status'] !== 206) {
            throw new StorageException("Azure: cannot read {$key}: " . self::error($response));
        }
    }

    public function stat(string $key): ?array
    {
        $response = $this->call('HEAD', $key);
        if ($response['status'] === 200) {
            return ['size' => (int) ($response['headers']['content-length'] ?? 0), 'isFolder' => false];
        }
        if ($response['status'] !== 404) {
            throw new StorageException("Azure: cannot check {$key}: " . self::error($response));
        }

        foreach ($this->listPage($key . '/', null, 1)['blobs'] as $unused) {
            return ['size' => 0, 'isFolder' => true];
        }

        return null;
    }

    public function delete(string $key): void
    {
        $response = $this->call('DELETE', $key);
        if ($response['status'] !== 202 && $response['status'] !== 404) {
            throw new StorageException("Azure: cannot delete {$key}: " . self::error($response));
        }
    }

    public function deleteFolder(string $key): void
    {
        foreach ($this->blobsUnder($key . '/') as $blob) {
            $this->delete($blob['name']);
        }
    }

    public function createFolder(string $key): void
    {
        // Azure has no folders; the database records them.
        StorageKey::assertSafe($key);
    }

    public function move(string $from, string $to): void
    {
        if ($this->call('HEAD', $from)['status'] === 200) {
            $this->copy($from, $to);
            $this->delete($from);

            return;
        }

        // A "folder": move every blob that has the prefix.
        $moved = false;
        foreach ($this->blobsUnder($from . '/') as $blob) {
            $target = $to . substr($blob['name'], strlen($from));
            $this->copy($blob['name'], $target);
            $this->delete($blob['name']);
            $moved = true;
        }
        if (!$moved) {
            // An empty folder exists only in the database; nothing to move.
            StorageKey::assertSafe($to);
        }
    }

    public function copy(string $from, string $to): void
    {
        $response = $this->call('PUT', $to, [], ['x-ms-copy-source' => $this->url($from)]);
        $this->expect($response, 202, "copy {$from}");

        // Copies inside one account usually finish at once; wait if not.
        $status = $response['headers']['x-ms-copy-status'] ?? 'success';
        for ($i = 0; $status === 'pending' && $i < 600; $i++) {
            usleep(500_000);
            $status = $this->call('HEAD', $to)['headers']['x-ms-copy-status'] ?? 'success';
        }
        if ($status !== 'success') {
            throw new StorageException("Azure: copy of {$from} ended with status {$status}.");
        }
    }

    public function listTree(string $prefix): iterable
    {
        $folders = [];
        foreach ($this->blobsUnder($prefix . '/') as $blob) {
            // Report the virtual folders between the prefix and the blob.
            $parts = explode('/', substr($blob['name'], strlen($prefix) + 1));
            array_pop($parts);
            $path = $prefix;
            foreach ($parts as $part) {
                $path .= '/' . $part;
                if (!isset($folders[$path])) {
                    $folders[$path] = true;
                    yield ['key' => $path, 'size' => 0, 'isFolder' => true];
                }
            }
            yield ['key' => $blob['name'], 'size' => $blob['size'], 'isFolder' => false];
        }
    }

    /**
     * The canonical string Azure signs. Public for tests.
     *
     * @param array<string, string> $headers lower-case names
     * @param array<string, string> $query
     */
    public function stringToSign(string $method, string $path, array $query, array $headers): string
    {
        $standard = ['content-encoding', 'content-language', 'content-length', 'content-md5', 'content-type', 'date',
            'if-modified-since', 'if-match', 'if-none-match', 'if-unmodified-since', 'range'];
        $lines = [$method];
        foreach ($standard as $name) {
            $value = $headers[$name] ?? '';
            // Since API version 2015-02-21 a zero Content-Length is signed as empty.
            $lines[] = $name === 'content-length' && $value === '0' ? '' : $value;
        }

        $msHeaders = array_filter($headers, static fn (string $name): bool => str_starts_with($name, 'x-ms-'), ARRAY_FILTER_USE_KEY);
        ksort($msHeaders);
        foreach ($msHeaders as $name => $value) {
            $lines[] = $name . ':' . trim($value);
        }

        $resource = '/' . $this->account . $path;
        $query = array_change_key_case($query, CASE_LOWER);
        ksort($query);
        foreach ($query as $name => $value) {
            $resource .= "\n" . $name . ':' . $value;
        }
        $lines[] = $resource;

        return implode("\n", $lines);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @param string|array{path: string, offset: int, length: int}|null $body
     * @param resource|null $sink
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function call(string $method, ?string $key, array $query = [], array $headers = [], string|array|null $body = null, $sink = null): array
    {
        $path = '/' . $this->container . ($key === null ? '' : '/' . self::encodeKey(StorageKey::assertSafe($key)));
        // Azurite puts the account name in the URL path; the signed resource must include it.
        $endpointPath = (string) parse_url($this->endpoint, PHP_URL_PATH);

        $length = is_array($body) ? $body['length'] : (is_string($body) ? strlen($body) : 0);
        $headers = array_change_key_case($headers, CASE_LOWER) + [
            'x-ms-date' => gmdate('D, d M Y H:i:s') . ' GMT',
            'x-ms-version' => self::API_VERSION,
        ];
        if (in_array($method, ['PUT', 'POST'], true)) {
            $headers['content-length'] = (string) $length;
        }

        $signature = base64_encode(hash_hmac(
            'sha256',
            $this->stringToSign($method, $endpointPath . $path, $query, $headers),
            (string) base64_decode($this->accountKey, true),
            true,
        ));
        $headers['authorization'] = "SharedKey {$this->account}:{$signature}";

        $url = $this->endpoint . $path . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));

        try {
            return $this->http->transfer($method, $url, $headers, $body, $sink, 3600);
        } catch (\RuntimeException $e) {
            throw new StorageException('Azure: ' . $e->getMessage(), 0, $e);
        }
    }

    /** @return \Generator<array{name: string, size: int}> */
    private function blobsUnder(string $prefix): \Generator
    {
        $marker = null;
        do {
            $page = $this->listPage($prefix, $marker, 5000);
            yield from $page['blobs'];
            $marker = $page['next'];
        } while ($marker !== null);
    }

    /** @return array{blobs: list<array{name: string, size: int}>, next: ?string} */
    private function listPage(string $prefix, ?string $marker, int $max): array
    {
        $query = ['restype' => 'container', 'comp' => 'list', 'prefix' => $prefix, 'maxresults' => (string) $max];
        if ($marker !== null) {
            $query['marker'] = $marker;
        }
        $response = $this->call('GET', null, $query);
        if ($response['status'] !== 200) {
            throw new StorageException('Azure: cannot list blobs: ' . self::error($response));
        }

        $xml = @simplexml_load_string($response['body']);
        if ($xml === false) {
            throw new StorageException('Azure: unreadable list response.');
        }
        $blobs = [];
        foreach ($xml->Blobs->Blob ?? [] as $blob) {
            $blobs[] = ['name' => (string) $blob->Name, 'size' => (int) $blob->Properties->{'Content-Length'}];
        }
        $next = trim((string) ($xml->NextMarker ?? ''));

        return ['blobs' => $blobs, 'next' => $next === '' ? null : $next];
    }

    private function url(string $key): string
    {
        return $this->endpoint . '/' . $this->container . '/' . self::encodeKey($key);
    }

    private static function encodeKey(string $key): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $key)));
    }

    /** @param array{status: int, body: string, headers: array<string, string>} $response */
    private function expect(array $response, int $status, string $what): void
    {
        if ($response['status'] !== $status) {
            throw new StorageException("Azure: cannot {$what}: " . self::error($response));
        }
    }

    /** @param array{status: int, body: string, headers: array<string, string>} $response */
    private static function error(array $response): string
    {
        $code = $response['headers']['x-ms-error-code'] ?? null;
        if ($code === null && preg_match('#<Code>([^<]+)</Code>#', $response['body'], $m) === 1) {
            $code = $m[1];
        }

        return "HTTP {$response['status']}" . ($code === null ? '' : " ({$code})");
    }
}
