<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

use KaririCode\Runtime\Contract\RuntimeDriver;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Sandbox\RequestSandbox;
use KaririCode\Runtime\ValueObject\RuntimeResult;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use Psr\Http\Server\RequestHandlerInterface;

/** Custom driver injected through Runtime::boot(driverFactory: …). */
final class TestRuntimeDriver implements RuntimeDriver
{
    public ?WorkerConfig $configured = null;

    public function __construct(
        public readonly RequestSandbox $sandbox,
        public readonly WorkerLifecycle $lifecycle,
    ) {
    }

    public static function isAvailable(): bool
    {
        return true;
    }

    public function configure(WorkerConfig $config): void
    {
        $this->configured = $config;
    }

    public function serve(RequestHandlerInterface $handler): void
    {
    }

    public function metrics(): RuntimeResult
    {
        return new RuntimeResult(DriverType::PhpFpm, 0, 0, 0.0, 0, 0.0);
    }
}
