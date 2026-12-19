<?php

declare(strict_types=1);

namespace CouchCMS\Container;

use Override;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;

final class ServiceContainer implements ContainerInterface
{
    /** @var array<string, callable(self): object> */
    private array $factories = [];

    /** @var array<string, object> */
    private array $instances = [];

    /** @var array<string, true> */
    private array $resolving = [];

    /**
     * @param callable(self): object $factory
     */
    public function set(string $id, callable $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id]);
    }

    public function instance(string $id, object $service): void
    {
        $this->instances[$id] = $service;
        unset($this->factories[$id]);
    }

    #[Override]
    public function get(string $id): object
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }

        if (!isset($this->factories[$id])) {
            throw new class ("Service '{$id}' not found in container.") extends RuntimeException implements NotFoundExceptionInterface {};
        }

        if (isset($this->resolving[$id])) {
            throw new class ("Circular service dependency detected for '{$id}'.") extends RuntimeException implements ContainerExceptionInterface {};
        }

        $this->resolving[$id] = true;

        try {
            $service = ($this->factories[$id])($this);
            $this->instances[$id] = $service;

            return $service;
        } finally {
            unset($this->resolving[$id]);
        }
    }

    #[Override]
    public function has(string $id): bool
    {
        return isset($this->instances[$id]) || isset($this->factories[$id]);
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    public function getTyped(string $id): object
    {
        $service = $this->get($id);
        if (!$service instanceof $id) {
            throw new class ("Resolved service for '{$id}' does not match expected type.") extends RuntimeException implements ContainerExceptionInterface {};
        }

        return $service;
    }
}
