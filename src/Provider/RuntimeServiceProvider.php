<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Provider;

use Closure;
use KaririCode\Contract\DI\BindableContainer;
use KaririCode\Contract\DI\ServiceProvider;
use KaririCode\Contract\Environment\EnvironmentResolver;
use KaririCode\Runtime\Configuration\Environment;
use KaririCode\Runtime\Runtime;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use Psr\Container\ContainerInterface;

// ── RuntimeServiceProvider ───────────────────────────────────────────
// Registers the runtime in the KaririCode framework container.
//
// The framework is not a dependency of this package (it depends on
// the runtime, not the reverse): the provider implements the
// ServiceProvider port of kariricode/contract and binds into any
// BindableContainer, such as kariricode/dependency-injection's, which
// passes itself (a PSR-11 container) to the factories (ADR-004).
// Containers of other frameworks should use RuntimeFactory directly.
//
// RequestSandbox is bound once and the Runtime binding reuses it, so a
// service registered through the container is the one restored after
// each request.
// ─────────────────────────────────────────────────────────────────────

/**
 * Registers WorkerConfig, RequestSandbox and Runtime as singletons in a
 * BindableContainer of kariricode/contract, with the Runtime built from the
 * container's own sandbox.
 *
 * Preconditions: the container passes itself, a PSR-11 container, to the
 * factories, as kariricode/dependency-injection does; other containers use
 * RuntimeFactory.
 *
 * Thread-safety: immutable; bind while the application boots.
 *
 * Side effects: register() writes three bindings; boot() does nothing.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Contract\DI\BindableContainer;
 * use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
 * use KaririCode\Runtime\Provider\RuntimeServiceProvider;
 * use KaririCode\Runtime\Runtime;
 * use Psr\Container\ContainerInterface;
 *
 * $container = new class implements BindableContainer, ContainerInterface {
 *     private array $factories = [];
 *     private array $services = [];
 *
 *     public function bind(
 *         string $abstract,
 *         callable|string|null $concrete,
 *         bool $singleton = false,
 *     ): void
 *     {
 *         $this->factories[$abstract] = $concrete;
 *     }
 *
 *     public function instance(string $abstract, mixed $value): void
 *     {
 *         $this->services[$abstract] = $value;
 *     }
 *
 *     public function has(string $id): bool
 *     {
 *         return isset($this->services[$id]) || isset($this->factories[$id]);
 *     }
 *
 *     public function get(string $id): mixed
 *     {
 *         return $this->services[$id] ??= $this->factories[$id]($this);
 *     }
 * };
 * (new RuntimeServiceProvider())->register($container);
 *
 * assert($container->get(Runtime::class)->sandbox === $container->get(RequestSandbox::class));
 * ```
 *
 * References: ADR-004; kariricode/contract DI\ServiceProvider; Spec V4.3.3
 * §5. ARFA 1.3 P4: integration through ports.
 *
 * @api
 */
final class RuntimeServiceProvider implements ServiceProvider
{
    /**
     * @param EnvironmentResolver|null $environment the application's source of variables; null reads the process environment
     */
    public function __construct(private readonly ?EnvironmentResolver $environment = null) {}

    #[\Override]
    public function register(BindableContainer $container): void
    {
        foreach ($this->bindings() as $id => $factory) {
            $container->bind(abstract: $id, concrete: $factory, singleton: true);
        }
    }

    #[\Override]
    public function boot(): void
    {
        // Nothing to boot eagerly: Runtime::run() is invoked explicitly
        // from the front controller after the application is built.
    }

    /**
     * Singleton factories, keyed by service id.
     *
     * @return array<class-string, Closure>
     */
    public function bindings(): array
    {
        $environment = $this->environment;

        return [
            WorkerConfig::class => static fn(): WorkerConfig => WorkerConfig::fromEnvironment(new Environment($environment)),
            RequestSandbox::class => static fn(): RequestSandbox => new RequestSandbox(),
            Runtime::class => static fn(ContainerInterface $container): Runtime => (new RuntimeFactory())($container),
        ];
    }
}
