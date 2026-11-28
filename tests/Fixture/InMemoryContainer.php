<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

use Closure;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Minimal container with the structural API RuntimeServiceProvider
 * expects (bind with a singleton flag) plus PSR-11 resolution.
 */
final class InMemoryContainer implements ContainerInterface
{
    /** @var array<string, Closure> */
    private array $factories = [];

    /** @var array<string, mixed> */
    private array $instances = [];

    /** @var array<string, bool> */
    public array $singletons = [];

    public function bind(string $id, Closure $factory, bool $singleton = false): void
    {
        $this->factories[$id] = $factory;
        $this->singletons[$id] = $singleton;
    }

    public function set(string $id, mixed $instance): void
    {
        $this->instances[$id] = $instance;
    }

    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }

        $factory = $this->factories[$id] ?? throw new RuntimeException("No entry for {$id}");
        $instance = $factory($this);

        if ($this->singletons[$id] ?? false) {
            $this->instances[$id] = $instance;
        }

        return $instance;
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->instances) || isset($this->factories[$id]);
    }
}
