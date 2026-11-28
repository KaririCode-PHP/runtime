<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Provider;

use KaririCode\Runtime\Runtime;
use KaririCode\Runtime\Sandbox\RequestSandbox;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use UnexpectedValueException;

// ── RuntimeFactory ───────────────────────────────────────────────────
// PSR-11 factory for Runtime: works with any container, no framework
// dependency. Optional services are taken from the container when
// present — above all its RequestSandbox, so the services an
// application registers there are the ones the runtime restores.
// ─────────────────────────────────────────────────────────────────────

final class RuntimeFactory
{
    public function __invoke(ContainerInterface $container): Runtime
    {
        return Runtime::boot(
            config: $this->optional($container, WorkerConfig::class) ?? WorkerConfig::fromEnvironment(),
            logger: $this->optional($container, LoggerInterface::class) ?? new NullLogger(),
            sandbox: $this->optional($container, RequestSandbox::class) ?? new RequestSandbox(),
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T|null
     */
    private function optional(ContainerInterface $container, string $id): ?object
    {
        if (!$container->has($id)) {
            return null;
        }

        $service = $container->get($id);

        if (!$service instanceof $id) {
            throw new UnexpectedValueException(
                sprintf('Container entry %s resolved to %s.', $id, get_debug_type($service)),
            );
        }

        return $service;
    }
}
