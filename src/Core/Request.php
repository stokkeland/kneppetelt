<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * An incoming HTTP request. `path` is the full URL path as the browser sent
 * it; {@see Url::routePath()} turns it into the app's route path.
 */
final class Request
{
    /** @var array<string, string> route parameters, filled in by the router */
    public array $params = [];

    /** Set by App before the handler runs. */
    public ?Session $session = null;

    /** The logged-in user (password and MFA done), set by App. */
    public ?\Kneppetelt\Users\User $user = null;

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, mixed> $server
     * @param array<string, string> $cookies
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $post = [],
        public readonly array $server = [],
        public readonly array $cookies = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? rawurldecode($path) : '/';

        /** @var array<string, string> $cookies */
        $cookies = $_COOKIE;

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $path,
            $_GET,
            $_POST,
            $_SERVER,
            $cookies,
        );
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $value = $this->server[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    public function isSecure(): bool
    {
        $https = $this->server['HTTPS'] ?? '';

        return (is_string($https) && $https !== '' && strtolower($https) !== 'off')
            || (string) ($this->server['SERVER_PORT'] ?? '') === '443';
    }

    public function param(string $name): ?string
    {
        return $this->params[$name] ?? null;
    }

    /** A POST field as a string ('' when missing or not a string). */
    public function input(string $name): string
    {
        $value = $this->post[$name] ?? '';

        return is_string($value) ? $value : '';
    }

    /** A query-string value ('' when missing or not a string). */
    public function queryValue(string $name): string
    {
        $value = $this->query[$name] ?? '';

        return is_string($value) ? $value : '';
    }
}
