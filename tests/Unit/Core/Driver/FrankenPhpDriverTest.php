<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Core\Driver;

use KaririCode\Runtime\Core\Driver\FrankenPhpDriver;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Core\Http\HttpMessageFactory;
use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Tests\Fixture\CallbackHandler;
use KaririCode\Runtime\Tests\Fixture\FrankenPhpSimulator;
use KaririCode\Runtime\Tests\Fixture\RecordingHook;
use KaririCode\Runtime\Tests\Fixture\SapiHeaders;
use KaririCode\Runtime\Tests\Fixture\ThrowingLogger;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use LogicException;
use KaririCode\Http\Core\Message\Response;
use KaririCode\Http\Core\Message\Stream;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FrankenPhpDriverTest extends TestCase
{
    private RecordingHook $hook;

    private FrankenPhpDriver $driver;

    protected function setUp(): void
    {
        $this->hook = new RecordingHook();
        $lifecycle = new WorkerLifecycle();
        $lifecycle->addHook($this->hook);
        $this->driver = new FrankenPhpDriver(new RequestSandbox(), $lifecycle, new HttpMessageFactory());
    }

    #[Test]
    public function aReportedFailureEmitsTheIncidentHeader(): void
    {
        $lifecycle = new WorkerLifecycle();
        $lifecycle->useErrorHandler(new \KaririCode\Runtime\Tests\Fixture\RecordingErrorHandler('sapi-7'));
        $this->driver = new FrankenPhpDriver(new RequestSandbox(), $lifecycle, new HttpMessageFactory());
        FrankenPhpSimulator::reset(pendingRequests: 1);
        $this->driver->configure(new WorkerConfig(DriverType::FrankenPhp, maxRequests: 1));
        SapiHeaders::record();
        ob_start();

        try {
            $this->driver->serve(new CallbackHandler(static fn() => throw new LogicException('private')));
            self::assertContains(['X-Correlation-ID: sapi-7', true, 500], SapiHeaders::$headers);
        } finally {
            ob_end_clean();
            SapiHeaders::stop();
        }
    }

    #[Test]
    public function recyclesAfterMaxRequestsEvenThoughTheSapiIgnoresCallbackReturns(): void
    {
        // Regression: v4.0.4 returned false from the callback to stop; the SAPI
        // discards that value, so the worker never recycled.
        FrankenPhpSimulator::reset(pendingRequests: 10);
        $this->driver->configure(new WorkerConfig(DriverType::FrankenPhp, maxRequests: 3));

        $output = $this->serve(new CallbackHandler(static fn() => new Response(200, '', [], \KaririCode\Http\Core\Message\Stream::fromString('ok'))));

        self::assertSame(3, FrankenPhpSimulator::$requestsDelivered);
        self::assertSame('okokok', $output);
        self::assertSame(3, $this->driver->metrics()->requestsHandled);
        self::assertSame(1, $this->hook->count(WorkerEvent::Stopping));
    }

    #[Test]
    public function stopsWhenTheServerStopsTheWorker(): void
    {
        FrankenPhpSimulator::reset(pendingRequests: 2);
        $this->driver->configure(new WorkerConfig(DriverType::FrankenPhp, maxRequests: 0));

        $this->serve(new CallbackHandler(static fn() => new Response(204)));

        self::assertSame(2, FrankenPhpSimulator::$requestsDelivered);
        self::assertSame(1, $this->hook->count(WorkerEvent::Started));
        self::assertSame(1, $this->hook->count(WorkerEvent::Stopping));
    }

    #[Test]
    public function failedRequestsCountTowardMaxRequests(): void
    {
        FrankenPhpSimulator::reset(pendingRequests: 5);
        $this->driver->configure(new WorkerConfig(DriverType::FrankenPhp, maxRequests: 2));

        $this->serve(new CallbackHandler(static fn() => throw new LogicException('down')));

        self::assertSame(2, FrankenPhpSimulator::$requestsDelivered);
        self::assertSame(2, $this->driver->metrics()->requestsFailed);
    }

    #[Group('fail-closed')]
    #[Test]
    public function aLoggerThatThrowsKeepsNeitherThe500NorTheNextRequestFromTheClient(): void
    {
        FrankenPhpSimulator::reset(pendingRequests: 3);
        $this->driver = new FrankenPhpDriver(new RequestSandbox(), new WorkerLifecycle(new ThrowingLogger()), new HttpMessageFactory());
        $requests = 0;
        $errorLog = ini_set('error_log', '/dev/null');
        SapiHeaders::record();

        try {
            $output = $this->serve(new CallbackHandler(static function () use (&$requests): Response {
                return ++$requests === 2 ? throw new LogicException('down') : new Response(200, '', [], Stream::fromString("ok;"));
            }));
        } finally {
            SapiHeaders::stop();
            ini_set('error_log', (string) $errorLog);
        }

        self::assertSame('ok;{"error":"Internal Server Error"}ok;', $output);
        self::assertSame([2, 1], [$this->driver->metrics()->requestsHandled, $this->driver->metrics()->requestsFailed]);
    }

    #[Test]
    public function memoryThresholdRecyclesAndEmitsTheEvent(): void
    {
        FrankenPhpSimulator::reset(pendingRequests: 5);
        $this->driver->configure(new WorkerConfig(DriverType::FrankenPhp, maxRequests: 0, memoryLimitMb: 1));

        $this->serve(new CallbackHandler(static fn() => new Response(200)));

        self::assertSame(1, FrankenPhpSimulator::$requestsDelivered);
        self::assertSame(1, $this->hook->count(WorkerEvent::MemoryLimitExceeded));
    }

    #[Test]
    public function availableOnlyInWorkerMode(): void
    {
        // The polyfill defines the function, as FrankenPHP classic mode does.
        self::assertFalse(FrankenPhpDriver::isAvailable());

        $_SERVER['FRANKENPHP_WORKER'] = '1';

        try {
            self::assertTrue(FrankenPhpDriver::isAvailable());
        } finally {
            unset($_SERVER['FRANKENPHP_WORKER']);
        }
    }

    #[Test]
    public function ignoresUserAbortSoAbortedConnectionsCannotWedgeTheWorker(): void
    {
        $previous = ignore_user_abort(false);
        FrankenPhpSimulator::reset(pendingRequests: 1);

        try {
            $this->serve(new CallbackHandler(static fn() => new Response(204)));

            self::assertSame(1, ignore_user_abort());
        } finally {
            ignore_user_abort((bool) $previous);
        }
    }

    #[Test]
    public function collectsGarbageAfterEveryResponse(): void
    {
        FrankenPhpSimulator::reset(pendingRequests: 3);
        $this->driver->configure(new WorkerConfig(DriverType::FrankenPhp, maxRequests: 0));
        $runs = gc_status()['runs'];

        $this->serve(new CallbackHandler(static function (): Response {
            $cycle = new \stdClass();
            $cycle->self = $cycle; // garbage only the cycle collector frees

            return new Response(204);
        }));

        self::assertGreaterThanOrEqual(3, gc_status()['runs'] - $runs);
    }

    private function serve(CallbackHandler $handler): string
    {
        ob_start();
        $this->driver->serve($handler);

        return (string) ob_get_clean();
    }
}
