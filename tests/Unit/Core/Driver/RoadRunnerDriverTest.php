<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Core\Driver;

use KaririCode\Runtime\Core\Driver\RoadRunnerDriver;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Exception\ConfigurationException;
use KaririCode\Runtime\Core\Http\HttpMessageFactory;
use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Tests\Fixture\CallbackHandler;
use KaririCode\Runtime\Tests\Fixture\FakePsr7Worker;
use KaririCode\Runtime\Tests\Fixture\RecordingHook;
use KaririCode\Runtime\Tests\Fixture\RecordingLogger;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use LogicException;
use KaririCode\Http\Core\Message\Response;
use KaririCode\Http\Core\Message\ServerRequest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Spiral\RoadRunner\WorkerInterface;
use UnexpectedValueException;

final class RoadRunnerDriverTest extends TestCase
{
    private RecordingHook $hook;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->hook = new RecordingHook();
        $this->logger = new RecordingLogger();
    }

    #[Test]
    public function aReportedFailureCarriesItsIdOnlyOnTheFailedRequest(): void
    {
        $fake = new FakePsr7Worker([new ServerRequest('GET', '/fail'), new ServerRequest('GET', '/ok'), null], self::createStub(WorkerInterface::class));
        $net = new \KaririCode\Runtime\Tests\Fixture\RecordingErrorHandler('rr-7');
        $lifecycle = new WorkerLifecycle($this->logger);
        $lifecycle->useErrorHandler($net);
        $driver = new RoadRunnerDriver(new RequestSandbox(), $lifecycle, new HttpMessageFactory(), $fake);
        $driver->configure(new WorkerConfig(DriverType::RoadRunner, maxRequests: 0));
        $driver->serve(new CallbackHandler(static fn($request) => $request->getUri()->getPath() === '/fail' ? throw new LogicException('private') : new Response(204)));

        self::assertSame(['rr-7'], $fake->responses[0]->getHeader('X-Correlation-ID'));
        self::assertFalse($fake->responses[1]->hasHeader('X-Correlation-ID'));
        self::assertCount(1, $net->reported);
        self::assertSame([], $this->logger->recordsAt(LogLevel::ERROR));
    }

    #[Test]
    public function servesUntilRoadRunnerStopsTheWorker(): void
    {
        $fake = new FakePsr7Worker([new ServerRequest('GET', '/a'), new ServerRequest('GET', '/b'), null], self::createStub(WorkerInterface::class));

        $this->driver($fake, new WorkerConfig(DriverType::RoadRunner, maxRequests: 0))
            ->serve(new CallbackHandler(static fn() => new Response(200, '', [], \KaririCode\Http\Core\Message\Stream::fromString('ok'))));

        self::assertCount(2, $fake->responses);
        self::assertSame(1, $this->hook->count(WorkerEvent::Started));
        self::assertSame(1, $this->hook->count(WorkerEvent::Stopping));
    }

    #[Group('fail-closed')]
    #[Test]
    public function malformedPayloadGets400AndServingContinues(): void
    {
        $fake = new FakePsr7Worker(
            [new UnexpectedValueException('bad frame'), new ServerRequest('GET', '/ok'), null],
            self::createStub(WorkerInterface::class),
        );

        $this->driver($fake, new WorkerConfig(DriverType::RoadRunner, maxRequests: 0))
            ->serve(new CallbackHandler(static fn() => new Response(200)));

        self::assertSame([400, 200], array_map(static fn($r) => $r->getStatusCode(), $fake->responses));
        self::assertCount(1, $this->logger->recordsAt(LogLevel::WARNING));
    }

    #[Group('fail-closed')]
    #[Test]
    public function handlerFailureAnswersGeneric500WithoutLeakingTheException(): void
    {
        // Regression: v4.0.4 sent (string) $exception — trace included — to RoadRunner.
        $fake = new FakePsr7Worker([new ServerRequest('GET', '/'), null], self::createStub(WorkerInterface::class));

        $this->driver($fake, new WorkerConfig(DriverType::RoadRunner, maxRequests: 0))
            ->serve(new CallbackHandler(static fn() => throw new LogicException('password=hunter2')));

        self::assertCount(1, $fake->responses);
        self::assertSame(500, $fake->responses[0]->getStatusCode());
        self::assertSame('{"error":"Internal Server Error"}', (string) $fake->responses[0]->getBody());
        self::assertCount(1, $this->logger->recordsAt(LogLevel::ERROR));
    }

    #[Test]
    public function recyclingUsesTheStopHandshake(): void
    {
        // Regression: v4.0.4 broke out and exited without telling RoadRunner.
        $worker = $this->createMock(WorkerInterface::class);
        $requests = array_map(static fn(int $i) => new ServerRequest('GET', "/{$i}"), range(1, 5));
        $fake = new FakePsr7Worker([...$requests, null], $worker);
        $worker->expects($this->once())->method('stop')->willReturnCallback(static function () use ($fake): void {
            $fake->stopHandshakeSent = true;
        });

        $driver = $this->driver($fake, new WorkerConfig(DriverType::RoadRunner, maxRequests: 2));
        $driver->serve(new CallbackHandler(static fn() => new Response(200)));

        self::assertCount(2, $fake->responses);
        self::assertSame(2, $driver->metrics()->requestsHandled);
        self::assertSame(1, $this->hook->count(WorkerEvent::Stopping));
    }

    #[Test]
    public function onlyHttpWorkersAreAvailable(): void
    {
        $_SERVER['RR_MODE'] = 'jobs';

        try {
            self::assertFalse(RoadRunnerDriver::isAvailable());
            $_SERVER['RR_MODE'] = 'http';
            self::assertTrue(RoadRunnerDriver::isAvailable());
        } finally {
            unset($_SERVER['RR_MODE']);
        }
    }

    #[Test]
    public function stopIsRequestedOnceWhileRoadRunnerDrainsTheWorker(): void
    {
        // RoadRunner may hand over requests already dispatched before its
        // stop command arrives; they are served without asking again.
        $worker = $this->createMock(WorkerInterface::class);
        $worker->expects($this->once())->method('stop');
        $requests = array_map(static fn(int $i) => new ServerRequest('GET', "/{$i}"), range(1, 3));
        $fake = new FakePsr7Worker([...$requests, null], $worker);

        $driver = $this->driver($fake, new WorkerConfig(DriverType::RoadRunner, maxRequests: 1));
        $driver->serve(new CallbackHandler(static fn() => new Response(200)));

        self::assertCount(3, $fake->responses);
        $recycling = array_values(array_filter(
            $this->logger->records,
            static fn(array $record): bool => ($record['context']['reason'] ?? null) === 'MaxRequests',
        ));
        self::assertCount(1, $recycling);
    }

    #[Test]
    public function collectsGarbageAfterEveryResponse(): void
    {
        $requests = array_map(static fn(int $i) => new ServerRequest('GET', "/{$i}"), range(1, 3));
        $fake = new FakePsr7Worker([...$requests, null], self::createStub(WorkerInterface::class));
        $driver = $this->driver($fake, new WorkerConfig(DriverType::RoadRunner, maxRequests: 0));
        $runs = gc_status()['runs'];

        $driver->serve(new CallbackHandler(static function (): Response {
            $cycle = new \stdClass();
            $cycle->self = $cycle; // garbage only the cycle collector frees

            return new Response(204);
        }));

        self::assertGreaterThanOrEqual(3, gc_status()['runs'] - $runs);
    }

    #[Group('fail-closed')]
    #[Test]
    public function servingOutsideRoadRunnerFailsInsteadOfConnecting(): void
    {
        $driver = new RoadRunnerDriver(new RequestSandbox(), new WorkerLifecycle(), new HttpMessageFactory());

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(9401);

        $driver->serve(new CallbackHandler(static fn() => new Response(200)));
    }

    private function driver(FakePsr7Worker $fake, WorkerConfig $config): RoadRunnerDriver
    {
        $lifecycle = new WorkerLifecycle($this->logger);
        $lifecycle->addHook($this->hook);
        $driver = new RoadRunnerDriver(new RequestSandbox(), $lifecycle, new HttpMessageFactory(), $fake);
        $driver->configure($config);

        return $driver;
    }
}
