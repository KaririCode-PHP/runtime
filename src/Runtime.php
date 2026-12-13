<?php

declare(strict_types=1);

namespace KaririCode\Runtime;

use Closure;
use KaririCode\Contract\ErrorHandling\ErrorHandler;
use KaririCode\Runtime\Contract\RuntimeDriver;
use KaririCode\Runtime\Contract\WorkerLifecycleHook;
use KaririCode\Runtime\Driver\FrankenPhpDriver;
use KaririCode\Runtime\Driver\PhpFpmDriver;
use KaririCode\Runtime\Driver\RoadRunnerDriver;
use KaririCode\Runtime\Driver\SwooleDriver;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Exception\ConfigurationException;
use KaririCode\Runtime\Http\HttpMessageFactory;
use KaririCode\Runtime\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Sandbox\RequestSandbox;
use KaririCode\Runtime\ValueObject\RuntimeResult;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

// ── Runtime ──────────────────────────────────────────────────────────
// Composition root of a worker: resolves the driver, wires the shared
// sandbox and lifecycle, runs the loop and terminates the process.
//
//   $runtime = Runtime::boot();
//   $runtime->sandbox->register('tenant', $tenantRegistry);
//   $runtime->useErrorHandler($errors);         // optional (ADR-009)
//   $runtime->run($kernel);                     // never returns
//
// An error handler, the process-level net of kariricode/contract's
// ErrorHandling port, is installed by run() before the driver serves,
// and every failed request is reported through it. Without one, nothing
// changes: a failed request is logged through PSR-3, and PHP's own
// handlers stay in place.
//
// Driver resolution has no silent fallback: a detected or explicit
// driver whose requirements are missing raises RT_9401 at boot.
// Falling back to request-per-process semantics inside FrankenPHP or
// RoadRunner would speak the wrong protocol to the server.
//
// Custom drivers are injected with $driverFactory, which receives the
// same sandbox and lifecycle the built-in drivers use. There is no
// process-global registry.
// ─────────────────────────────────────────────────────────────────────

/**
 * The composition root of a worker: resolves the driver, wires the shared
 * sandbox and lifecycle, serves until the driver's loop ends and exits so
 * the process manager starts a fresh worker.
 *
 * Preconditions: a detected or explicit driver must have its requirements,
 * or boot() fails with RT_9401; there is no fallback driver. A custom
 * driver comes from $driverFactory, with the same sandbox and lifecycle.
 *
 * Thread-safety: one instance per worker process.
 *
 * Side effects: run() installs the error handler, when there is one,
 * serves requests and ends the process with exit(0).
 *
 * Example:
 *
 *     $runtime = Runtime::boot();
 *     $runtime->sandbox->register('tenant', $tenantRegistry);
 *     $runtime->useErrorHandler($errors); // optional: the process-level net
 *     $runtime->run($kernel); // never returns
 *
 * References: ADR-001, ADR-005, ADR-009; SPEC-001 §2. ARFA 1.3 P1: an
 * explicit composition root.
 *
 * @api
 */
final class Runtime
{
    public readonly RequestSandbox $sandbox;

    /** The process-level net run() installs; null until useErrorHandler() names one. */
    public private(set) ?ErrorHandler $errorHandler = null;

    private readonly WorkerLifecycle $lifecycle;

    private readonly RuntimeDriver $driver;

    /**
     * @param (Closure(RequestSandbox, WorkerLifecycle): RuntimeDriver)|null $driverFactory
     */
    private function __construct(
        WorkerConfig $config,
        LoggerInterface $logger,
        RequestSandbox $sandbox,
        ?Closure $driverFactory,
    ) {
        $this->sandbox = $sandbox;
        $this->lifecycle = new WorkerLifecycle($logger);
        $this->driver = $driverFactory === null
            ? $this->createDriver($config->driver)
            : $driverFactory($sandbox, $this->lifecycle);
        $this->driver->configure($config);
    }

    /**
     * @param WorkerConfig|null $config null reads KARIRICODE_* environment variables
     * @param RequestSandbox $sandbox pass the container's instance so services it registers are isolated
     * @param (Closure(RequestSandbox, WorkerLifecycle): RuntimeDriver)|null $driverFactory custom driver
     *
     * @throws ConfigurationException RT_9400 to RT_9402, RT_9410 or RT_9411 on configuration or driver problems
     */
    public static function boot(
        ?WorkerConfig $config = null,
        LoggerInterface $logger = new NullLogger(),
        RequestSandbox $sandbox = new RequestSandbox(),
        ?Closure $driverFactory = null,
    ): self {
        return new self(config: $config ?? WorkerConfig::fromEnvironment(), logger: $logger, sandbox: $sandbox, driverFactory: $driverFactory);
    }

    /**
     * Installs the error handler, when there is one, serves until the
     * driver's loop ends (recycle or server shutdown), then exits so the
     * process manager can start a fresh worker.
     */
    public function run(RequestHandlerInterface $handler): never
    {
        $this->errorHandler?->install();
        $this->driver->serve($handler);

        exit(0);
    }

    /**
     * Gives the worker the process-level net: run() installs it before the
     * driver serves, and each failed request is reported through it, once,
     * under its correlation ID, in place of the PSR-3 error record (ADR-009).
     * A later call replaces it before run().
     */
    public function useErrorHandler(ErrorHandler $errorHandler): self
    {
        $this->errorHandler = $errorHandler;
        $this->lifecycle->useErrorHandler($errorHandler);

        return $this;
    }

    public function addLifecycleHook(WorkerLifecycleHook $hook): self
    {
        $this->lifecycle->addHook($hook);

        return $this;
    }

    public function metrics(): RuntimeResult
    {
        return $this->driver->metrics();
    }

    private function createDriver(DriverType $type): RuntimeDriver
    {
        $isAvailable = match ($type) {
            DriverType::FrankenPhp => FrankenPhpDriver::isAvailable(),
            DriverType::RoadRunner => RoadRunnerDriver::isAvailable(),
            DriverType::Swoole => SwooleDriver::isAvailable(),
            DriverType::PhpFpm => PhpFpmDriver::isAvailable(),
        };

        if (!$isAvailable) {
            throw ConfigurationException::driverUnavailable($type->value, self::requirements($type));
        }

        $messageFactory = new HttpMessageFactory();

        return match ($type) {
            DriverType::FrankenPhp => new FrankenPhpDriver(sandbox: $this->sandbox, lifecycle: $this->lifecycle, messageFactory: $messageFactory),
            DriverType::RoadRunner => new RoadRunnerDriver(sandbox: $this->sandbox, lifecycle: $this->lifecycle, messageFactory: $messageFactory),
            DriverType::Swoole => new SwooleDriver(sandbox: $this->sandbox, lifecycle: $this->lifecycle, messageFactory: $messageFactory),
            DriverType::PhpFpm => new PhpFpmDriver(sandbox: $this->sandbox, lifecycle: $this->lifecycle, messageFactory: $messageFactory),
        };
    }

    private static function requirements(DriverType $type): string
    {
        return match ($type) {
            DriverType::FrankenPhp => 'FrankenPHP worker mode (FRANKENPHP_WORKER) plus nyholm/psr7 and nyholm/psr7-server',
            DriverType::RoadRunner => 'RR_MODE=http (set by RoadRunner) plus spiral/roadrunner-http and nyholm/psr7',
            DriverType::Swoole => 'ext-swoole or ext-openswoole plus nyholm/psr7 and nyholm/psr7-server',
            DriverType::PhpFpm => 'nyholm/psr7 and nyholm/psr7-server',
        };
    }
}
