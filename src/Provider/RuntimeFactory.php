<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Provider;

use KaririCode\Contract\ErrorHandling\ErrorHandler;
use KaririCode\Runtime\Exception\ContainerEntryException;
use KaririCode\Runtime\Runtime;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

// ── RuntimeFactory ───────────────────────────────────────────────────
// PSR-11 factory for Runtime: works with any container, no framework
// dependency. Optional services are taken from the container when
// present — above all its RequestSandbox, so the services an
// application registers there are the ones the runtime restores, and an
// ErrorHandler bound under the contract's name, which run() installs.
// ─────────────────────────────────────────────────────────────────────

/**
 * Builds a Runtime from any PSR-11 container, taking WorkerConfig,
 * LoggerInterface and RequestSandbox from it when they are bound, so the
 * services an application registers in the container's sandbox are the
 * ones the runtime restores, and the process-level net bound under
 * kariricode/contract's ErrorHandling\ErrorHandler (ADR-009).
 *
 * Preconditions: entries bound under those class names hold instances of
 * them; another type fails with RT_9420.
 *
 * Thread-safety: stateless.
 *
 * Side effects: boots the Runtime, which reads the environment when the
 * container has no WorkerConfig.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
 * use KaririCode\Runtime\Provider\RuntimeFactory;
 * use Psr\Container\ContainerInterface;
 *
 * $container = new class implements ContainerInterface {
 *     public RequestSandbox $sandbox;
 *
 *     public function __construct()
 *     {
 *         $this->sandbox = new RequestSandbox();
 *     }
 *
 *     public function get(string $id): mixed
 *     {
 *         return $this->sandbox;
 *     }
 *
 *     public function has(string $id): bool
 *     {
 *         return $id === RequestSandbox::class;
 *     }
 * };
 * $runtime = (new RuntimeFactory())($container);
 *
 * assert($runtime->sandbox === $container->sandbox);
 * ```
 *
 * References: ADR-004, ADR-009; Spec V4.3.3 §5. ARFA 1.3 P4: no
 * framework required.
 *
 * @see https://www.php-fig.org/psr/psr-11/
 *
 * @api
 */
final class RuntimeFactory
{
    public function __invoke(ContainerInterface $container): Runtime
    {
        $runtime = Runtime::boot(
            config: $this->optional($container, WorkerConfig::class) ?? WorkerConfig::fromEnvironment(),
            logger: $this->optional($container, LoggerInterface::class) ?? new NullLogger(),
            sandbox: $this->optional($container, RequestSandbox::class) ?? new RequestSandbox(),
        );
        $errorHandler = $this->optional($container, ErrorHandler::class);

        return $errorHandler === null ? $runtime : $runtime->useErrorHandler($errorHandler);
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
            throw ContainerEntryException::unexpectedType($id, get_debug_type($service));
        }

        return $service;
    }
}
