<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit;

use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Exception\ConfigurationException;
use KaririCode\Runtime\Exception\DriverUnavailableException;
use KaririCode\Runtime\Runtime;
use KaririCode\Runtime\Tests\Fixture\RecordingErrorHandler;
use KaririCode\Runtime\Tests\Fixture\RecordingHook;
use KaririCode\Runtime\Tests\Fixture\TestRuntimeDriver;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RuntimeTest extends TestCase
{
    #[Test]
    public function bootsTheExplicitDriver(): void
    {
        $runtime = Runtime::boot(new WorkerConfig(DriverType::PhpFpm));

        $metrics = $runtime->metrics();
        self::assertSame(DriverType::PhpFpm, $metrics->driver);
        self::assertSame(0, $metrics->totalRequests());
    }

    #[Test]
    public function exposesTheSandboxItWasGiven(): void
    {
        $sandbox = new RequestSandbox();

        $runtime = Runtime::boot(new WorkerConfig(DriverType::PhpFpm), sandbox: $sandbox);

        self::assertSame($sandbox, $runtime->sandbox);
    }

    #[Test]
    public function driverFactoryReceivesTheSharedSandboxAndLifecycle(): void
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

    #[Test]
    public function thereIsNoErrorHandlerUntilOneIsGiven(): void
    {
        self::assertNull(Runtime::boot(new WorkerConfig(DriverType::PhpFpm))->errorHandler);
    }

    #[Test]
    public function theErrorHandlerReportsTheFailedRequestsOfTheSharedLifecycle(): void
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

    #[Test]
    public function aLaterErrorHandlerReplacesTheFirst(): void
    {
        $first = new RecordingErrorHandler('first');
        $second = new RecordingErrorHandler('second');
        $runtime = Runtime::boot(new WorkerConfig(DriverType::PhpFpm))->useErrorHandler($first)->useErrorHandler($second);

        self::assertSame($second, $runtime->errorHandler);
    }

    #[Group('fail-closed')]
    #[Test]
    public function unavailableExplicitDriverFailsInsteadOfFallingBack(): void
    {
        // Not in FrankenPHP worker mode (no FRANKENPHP_WORKER): falling back to
        // request-per-process semantics would speak the wrong protocol.
        $this->expectExceptionObject(DriverUnavailableException::frankenPhpWorker());

        Runtime::boot(new WorkerConfig(DriverType::FrankenPhp));
    }

    #[Group('fail-closed')]
    #[Test]
    public function roadRunnerRequiresItsHttpMode(): void
    {
        $this->expectExceptionObject(DriverUnavailableException::roadRunnerHttp());

        Runtime::boot(new WorkerConfig(DriverType::RoadRunner));
    }

    #[Group('fail-closed')]
    #[Test]
    public function swooleWithoutTheExtensionFailsNamingIt(): void
    {
        if (extension_loaded('swoole') || extension_loaded('openswoole')) {
            self::markTestSkipped('Swoole is loaded here.');
        }

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('ext-swoole or ext-openswoole');

        Runtime::boot(new WorkerConfig(DriverType::Swoole));
    }

    #[Test]
    public function bootsFrankenPhpInWorkerMode(): void
    {
        $_SERVER['FRANKENPHP_WORKER'] = '1';

        try {
            self::assertSame(DriverType::FrankenPhp, Runtime::boot(new WorkerConfig(DriverType::FrankenPhp))->metrics()->driver);
        } finally {
            unset($_SERVER['FRANKENPHP_WORKER']);
        }
    }

    #[Test]
    public function bootsRoadRunnerForHttpWorkers(): void
    {
        $_SERVER['RR_MODE'] = 'http';

        try {
            self::assertSame(DriverType::RoadRunner, Runtime::boot(new WorkerConfig(DriverType::RoadRunner))->metrics()->driver);
        } finally {
            unset($_SERVER['RR_MODE']);
        }
    }
}
