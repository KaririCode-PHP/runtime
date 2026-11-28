<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

use KaririCode\Contract\DI\BindableContainer;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Minimal BindableContainer (kariricode/contract) that is also a PSR-11
 * container and passes itself to factories, as
 * kariricode/dependency-injection does.
 */
final class InMemoryContainer implements BindableContainer, ContainerInterface
{
    /** @var array<string, callable> */
    private array $factories = [];

    /** @var array<string, mixed> */
    private array $instances = [];

    /** @var array<string, bool> */
    public array $singletons = [];

    #[\Override]
    public function bind(string $abstract, callable|string|null $concrete, bool $singleton = false): void
    {
        if (!is_callable($concrete)) {
            throw new RuntimeException("Only callable factories are supported, not the one bound to {$abstract}");
        }

        $this->factories[$abstract] = $concrete;
        $this->singletons[$abstract] = $singleton;
    }

    #[\Override]
    public function instance(string $abstract, mixed $value): void
    {
        $this->instances[$abstract] = $value;
    }

    public function set(string $id, mixed $instance): void
    {
        $this->instance($id, $instance);
    }

    #[\Override]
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

    #[\Override]
    public function has(string $id): bool
    {
        return array_key_exists($id, $this->instances) || isset($this->factories[$id]);
    }
}
