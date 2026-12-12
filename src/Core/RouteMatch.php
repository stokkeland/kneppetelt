<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/** The result of {@see Router::match()}. */
final class RouteMatch
{
    public const FOUND = 'found';
    public const NOT_FOUND = 'not_found';
    public const METHOD_NOT_ALLOWED = 'method_not_allowed';

    /** @var callable|null */
    public readonly mixed $handler;

    /**
     * @param array<string, string> $params
     * @param list<string> $allowedMethods
     */
    private function __construct(
        public readonly string $status,
        ?callable $handler = null,
        public readonly array $params = [],
        public readonly array $allowedMethods = [],
    ) {
        $this->handler = $handler;
    }

    /** @param array<string, string> $params */
    public static function found(callable $handler, array $params): self
    {
        return new self(self::FOUND, $handler, $params);
    }

    public static function notFound(): self
    {
        return new self(self::NOT_FOUND);
    }

    /** @param list<string> $allowed */
    public static function methodNotAllowed(array $allowed): self
    {
        return new self(self::METHOD_NOT_ALLOWED, null, [], $allowed);
    }
}
