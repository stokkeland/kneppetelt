<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * A small service container: each service is built once, on first use, from
 * a factory registered in src/services.php.
 */
final class Container
{
    /** @var array<string, callable(self): object> */
    private array $factories = [];

    /** @var array<string, object> */
    private array $instances = [];

    /** @param callable(self): object $factory */
    public function set(string $id, callable $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id]);
    }

    /** Replaces a service with a ready-made instance (used by tests). */
    public function instance(string $id, object $service): void
    {
        $this->instances[$id] = $service;
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    public function get(string $id): object
    {
        if (!isset($this->instances[$id])) {
            if (!isset($this->factories[$id])) {
                throw new \LogicException("No service registered for {$id}.");
            }
            $this->instances[$id] = ($this->factories[$id])($this);
        }

        $service = $this->instances[$id];
        if (!$service instanceof $id) {
            throw new \LogicException("Service {$id} has the wrong type.");
        }

        return $service;
    }

    public function has(string $id): bool
    {
        return isset($this->factories[$id]) || isset($this->instances[$id]);
    }
}
