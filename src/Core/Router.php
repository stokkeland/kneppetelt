<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Maps a method and route path to a handler.
 *
 * Patterns use `{name}` for one path segment, or `{name:regex}` for a custom
 * match, e.g. `/s/{token}` or `/app/spaces/{slug}/{path:.*}`.
 */
final class Router
{
    /** @var list<array{methods: list<string>, regex: string, handler: callable}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->add(['GET', 'HEAD'], $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add(['POST'], $pattern, $handler);
    }

    /** @param list<string> $methods */
    public function add(array $methods, string $pattern, callable $handler): void
    {
        $this->routes[] = [
            'methods' => array_map('strtoupper', $methods),
            'regex' => self::compile($pattern),
            'handler' => $handler,
        ];
    }

    public function match(string $method, string $path): RouteMatch
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $matches) !== 1) {
                continue;
            }
            if (!in_array(strtoupper($method), $route['methods'], true)) {
                array_push($allowed, ...$route['methods']);
                continue;
            }

            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);

            return RouteMatch::found($route['handler'], array_map('strval', $params));
        }

        return $allowed === []
            ? RouteMatch::notFound()
            : RouteMatch::methodNotAllowed(array_values(array_unique($allowed)));
    }

    public static function compile(string $pattern): string
    {
        $regex = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)(?::([^}]+))?\}|([^{]+)/',
            static function (array $m): string {
                if (isset($m[3]) && $m[3] !== '') {
                    return preg_quote($m[3], '#');
                }
                $part = isset($m[2]) && $m[2] !== '' ? $m[2] : '[^/]+';

                return '(?P<' . $m[1] . '>' . $part . ')';
            },
            $pattern,
        );

        return '#^' . $regex . '$#u';
    }
}
