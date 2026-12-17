<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit;

use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Exception\ConfigurationException;
use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Runtime;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Tests\Fixture\RecordingErrorHandler;
use KaririCode\Runtime\Tests\Fixture\RecordingHook;
use KaririCode\Runtime\Tests\Fixture\TestRuntimeDriver;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use PHPUnit\Framework\TestCase;

final class RuntimeTest extends TestCase
{
    public function testBootsTheExplicitDriver(): void
    {
        $runtime = Runtime::boot(new WorkerConfig(DriverType::PhpFpm));

        $metrics = $runtime->metrics();
        self::assertSame(DriverType::PhpFpm, $metrics->driver);
        self::assertSame(0, $metrics->totalRequests());
    }

    public function testExposesTheSandboxItWasGiven(): void
    {
        $sandbox = new RequestSandbox();

        $runtime = Runtime::boot(new WorkerConfig(DriverType::PhpFpm), sandbox: $sandbox);

        self::assertSame($sandbox, $runtime->sandbox);
    }

    public function testDriverFactoryReceivesTheSharedSandboxAndLifecycle(): void
    {
        $sandbox = new RequestSandbox();
        $config = new WorkerConfig(DriverType::Swoole);
        $driver = null;

        $runtime = Runtime::boot(
            $config,
            sandbox: $sandbox,
            driverFactory: static function (RequestSandbox $s, WorkerLifecycle $l) use (&$driver): TestRuntimeDriver {
                return $driver = new TestRuntimeDriver($s, $l);
            },
        );

        self::assertInstanceOf(TestRuntimeDriver::class, $driver);
        self::assertSame($sandbox, $driver->sandbox);
        self::assertSame($config, $driver->configured, 'configure() runs once with the boot config');

        $hook = new RecordingHook();
        self::assertSame($runtime, $runtime->addLifecycleHook($hook));
        $driver->lifecycle->emit(WorkerEvent::Started);
        self::assertSame([WorkerEvent::Started], $hook->events);
    }

    public function testThereIsNoErrorHandlerUntilOneIsGiven(): void
    {
        self::assertNull(Runtime::boot(new WorkerConfig(DriverType::PhpFpm))->errorHandler);
    }

    public function testTheErrorHandlerReportsTheFailedRequestsOfTheSharedLifecycle(): void
    {
        $driver = null;
        $runtime = Runtime::boot(
            new WorkerConfig(DriverType::Swoole),
            driverFactory: static function (RequestSandbox $s, WorkerLifecycle $l) use (&$driver): TestRuntimeDriver {
                return $driver = new TestRuntimeDriver($s, $l);
            },
        );
        self::assertInstanceOf(TestRuntimeDriver::class, $driver);
        $errors = new RecordingErrorHandler();
        $failure = new \LogicException('connection to db.internal refused');

        self::assertSame($runtime, $runtime->useErrorHandler($errors));
        $driver->lifecycle->requestFailed($failure);

        self::assertSame($errors, $runtime->errorHandler);
        self::assertSame([$failure], $errors->reported);
        self::assertSame(0, $errors->installations, 'run() installs it, not boot()');
    }

    public function testALaterErrorHandlerReplacesTheFirst(): void
    {
        $first = new RecordingErrorHandler('first');
        $second = new RecordingErrorHandler('second');
        $runtime = Runtime::boot(new WorkerConfig(DriverType::PhpFpm))->useErrorHandler($first)->useErrorHandler($second);

        self::assertSame($second, $runtime->errorHandler);
    }

    public function testUnavailableExplicitDriverFailsInsteadOfFallingBack(): void
    {
        // Not in FrankenPHP worker mode (no FRANKENPHP_WORKER): falling back to
        // request-per-process semantics would speak the wrong protocol.
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(9401);

        Runtime::boot(new WorkerConfig(DriverType::FrankenPhp));
    }

    public function testRoadRunnerRequiresItsHttpMode(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(9401);

        Runtime::boot(new WorkerConfig(DriverType::RoadRunner));
    }

    public function testSwooleWithoutTheExtensionFailsNamingIt(): void
    {
        if (extension_loaded('swoole') || extension_loaded('openswoole')) {
            self::markTestSkipped('Swoole is loaded here.');
        }

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('ext-swoole or ext-openswoole');

        Runtime::boot(new WorkerConfig(DriverType::Swoole));
    }

    public function testBootsFrankenPhpInWorkerMode(): void
    {
        $_SERVER['FRANKENPHP_WORKER'] = '1';

        try {
            self::assertSame(DriverType::FrankenPhp, Runtime::boot(new WorkerConfig(DriverType::FrankenPhp))->metrics()->driver);
        } finally {
            unset($_SERVER['FRANKENPHP_WORKER']);
        }
    }

    public function testBootsRoadRunnerForHttpWorkers(): void
    {
        $_SERVER['RR_MODE'] = 'http';

        try {
            self::assertSame(DriverType::RoadRunner, Runtime::boot(new WorkerConfig(DriverType::RoadRunner))->metrics()->driver);
        } finally {
            unset($_SERVER['RR_MODE']);
        }
    }
}
