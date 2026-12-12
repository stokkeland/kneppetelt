<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Builds every URL the application emits, from the `app.base_url` setting.
 *
 * Works the same at a domain root (`https://files.example.com`) and in a
 * subdirectory (`https://example.com/files`). Templates and controllers must
 * never hard-code a leading "/": always go through this class.
 */
final class Url
{
    private string $origin;
    private string $basePath;

    public function __construct(string $baseUrl, private readonly string $root = '')
    {
        $baseUrl = rtrim(trim($baseUrl), '/');
        $parts = $baseUrl === '' ? [] : parse_url($baseUrl);
        if ($parts === false) {
            throw new \InvalidArgumentException("Invalid base_url: {$baseUrl}");
        }

        $this->origin = isset($parts['scheme'], $parts['host'])
            ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            : '';
        $this->basePath = rtrim($parts['path'] ?? '', '/');
    }

    /** The path the app lives under: '' at a domain root, or e.g. '/files'. */
    public function basePath(): string
    {
        return $this->basePath;
    }

    /**
     * A URL path for use in pages, e.g. to('/app/spaces') -> '/files/app/spaces'.
     *
     * @param array<string, scalar> $query
     */
    public function to(string $path = '/', array $query = []): string
    {
        $url = $this->basePath . '/' . ltrim($path, '/');

        return $query === [] ? $url : $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * A full URL including scheme and host, for emails and redirects to other sites.
     *
     * @param array<string, scalar> $query
     */
    public function absolute(string $path = '/', array $query = []): string
    {
        if ($this->origin === '') {
            throw new \LogicException('app.base_url must be set to build absolute URLs.');
        }

        return $this->origin . $this->to($path, $query);
    }

    /** A URL for a static file under assets/ or themes/, with a cache-busting version. */
    public function asset(string $path): string
    {
        $path = ltrim($path, '/');
        $file = $this->root . '/' . $path;
        $version = $this->root !== '' && is_file($file) ? (string) filemtime($file) : null;

        return $this->to($path, $version === null ? [] : ['v' => $version]);
    }

    /**
     * Turns a request path into an app route path by removing the base path.
     * Returns null if the request is not under the base path.
     */
    public function routePath(string $requestPath): ?string
    {
        if ($this->basePath === '') {
            return $requestPath === '' ? '/' : $requestPath;
        }
        if ($requestPath === $this->basePath) {
            return '/';
        }
        if (str_starts_with($requestPath, $this->basePath . '/')) {
            return substr($requestPath, strlen($this->basePath));
        }

        return null;
    }
}
