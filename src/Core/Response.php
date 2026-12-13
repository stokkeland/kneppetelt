<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/** An outgoing HTTP response. */
final class Response
{
    /** @var array<string, string> */
    private array $headers = [];

    /** @var array<string, array{0: string, 1: array<string, mixed>}> */
    private array $cookies = [];

    /** @var (\Closure(): void)|null writes the body itself (large downloads) */
    private ?\Closure $writer = null;

    /** @param array<string, string> $headers */
    public function __construct(
        private string $body = '',
        private int $status = 200,
        array $headers = [],
    ) {
        foreach ($headers as $name => $value) {
            $this->setHeader($name, $value);
        }
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** @param array<array-key, mixed> $data */
    public static function json(array $data, int $status = 200): self
    {
        return new self(
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'],
        );
    }

    /**
     * A response whose body is produced by $writer at send time (e.g. a file
     * streamed from storage), so large files never sit in memory.
     *
     * @param callable(): void $writer
     * @param array<string, string> $headers
     */
    public static function stream(callable $writer, int $status = 200, array $headers = []): self
    {
        $response = new self('', $status, $headers);
        $response->writer = \Closure::fromCallable($writer);

        return $response;
    }

    public function isStream(): bool
    {
        return $this->writer !== null;
    }

    public static function redirect(string $location, int $status = 303): self
    {
        return new self('', $status, ['Location' => $location]);
    }

    public function setHeader(string $name, string $value): self
    {
        // Header injection guard: values may never contain line breaks.
        if (preg_match('/[\r\n]/', $name . $value) === 1) {
            throw new \InvalidArgumentException('Header names and values may not contain line breaks.');
        }
        $this->headers[$this->normalize($name)] = $value;

        return $this;
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[$this->normalize($name)]);
    }

    public function header(string $name): ?string
    {
        return $this->headers[$this->normalize($name)] ?? null;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    /**
     * Adds a Set-Cookie. Defaults are the safe ones: HttpOnly, SameSite=Lax.
     *
     * @param array{expires?: int, path?: string, secure?: bool, httponly?: bool, samesite?: string} $options
     */
    public function setCookie(string $name, string $value, array $options = []): self
    {
        $this->cookies[$name] = [$value, $options + ['path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']];

        return $this;
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> */
    public function cookies(): array
    {
        return $this->cookies;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            header_remove('X-Powered-By');
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
            foreach ($this->cookies as $name => [$value, $options]) {
                setcookie($name, $value, $options);
            }
        }
        if ($this->writer !== null) {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
                return;
            }
            // Stream straight to the client: no output buffering of large files.
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            set_time_limit(0);
        }
        $this->writeBody();
    }

    /** Writes just the body (streamed or not) to the output. Tests capture it with ob_start(). */
    public function writeBody(): void
    {
        if ($this->writer !== null) {
            ($this->writer)();

            return;
        }
        echo $this->body;
    }

    private function normalize(string $name): string
    {
        return str_replace(' ', '-', ucwords(strtolower(str_replace('-', ' ', $name))));
    }
}
