<?php

declare(strict_types=1);

namespace KaririCode\Runtime;

use Closure;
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
//   $runtime->run($kernel);                     // never returns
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

final class Runtime
{
    public readonly RequestSandbox $sandbox;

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
     * @throws ConfigurationException RT_9400, RT_9401 or RT_9402 on configuration or driver problems
     */
    public static function boot(
        ?WorkerConfig $config = null,
        LoggerInterface $logger = new NullLogger(),
        RequestSandbox $sandbox = new RequestSandbox(),
        ?Closure $driverFactory = null,
    ): self {
        return new self($config ?? WorkerConfig::fromEnvironment(), $logger, $sandbox, $driverFactory);
    }

    /**
     * Serves until the driver's loop ends (recycle or server shutdown),
     * then exits so the process manager can start a fresh worker.
     */
    public function run(RequestHandlerInterface $handler): never
    {
        $this->driver->serve($handler);

        exit(0);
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
            DriverType::FrankenPhp => new FrankenPhpDriver($this->sandbox, $this->lifecycle, $messageFactory),
            DriverType::RoadRunner => new RoadRunnerDriver($this->sandbox, $this->lifecycle, $messageFactory),
            DriverType::Swoole => new SwooleDriver($this->sandbox, $this->lifecycle, $messageFactory),
            DriverType::PhpFpm => new PhpFpmDriver($this->sandbox, $this->lifecycle, $messageFactory),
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
