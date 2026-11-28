<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Provider;

use Closure;
use KaririCode\Runtime\Runtime;
use KaririCode\Runtime\Sandbox\RequestSandbox;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use Psr\Container\ContainerInterface;

// ── RuntimeServiceProvider ───────────────────────────────────────────
// Registers the runtime in the KaririCode framework container.
//
// The framework is not a dependency of this package (it depends on
// the runtime, not the reverse), so the container is received as
// `object` and must provide bind(string $id, Closure $factory,
// bool $singleton) and pass a PSR-11 container to factories. That
// structural assumption is the only untyped call in the package and is
// documented in ADR-004. Containers of other frameworks should use
// RuntimeFactory directly.
//
// RequestSandbox is bound once and the Runtime binding reuses it, so a
// service registered through the container is the one restored after
// each request.
// ─────────────────────────────────────────────────────────────────────

final class RuntimeServiceProvider
{
    public function register(object $container): void
    {
        foreach ($this->bindings() as $id => $factory) {
            // @phpstan-ignore method.notFound (framework container, structural contract — ADR-004)
            $container->bind($id, $factory, singleton: true);
        }
    }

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
        return [
            WorkerConfig::class => static fn (): WorkerConfig => WorkerConfig::fromEnvironment(),
            RequestSandbox::class => static fn (): RequestSandbox => new RequestSandbox(),
            Runtime::class => static fn (ContainerInterface $container): Runtime => (new RuntimeFactory())($container),
        ];
    }
}
