<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Core\Lifecycle;

use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Exception\SandboxException;
use KaririCode\Runtime\Core\Lifecycle\RequestCycle;
use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Tests\Fixture\RecordingHook;
use KaririCode\Runtime\Tests\Fixture\RecordingLogger;
use KaririCode\Runtime\Tests\Fixture\StatefulService;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use RuntimeException;

final class RequestCycleTest extends TestCase
{
    private RequestSandbox $sandbox;

    private RecordingHook $hook;

    private RecordingLogger $logger;

    private RequestCycle $cycle;

    protected function setUp(): void
    {
        $this->sandbox = new RequestSandbox();
        $this->hook = new RecordingHook();
        $this->logger = new RecordingLogger();
        $lifecycle = new WorkerLifecycle($this->logger);
        $lifecycle->addHook($this->hook);
        $this->cycle = new RequestCycle($this->sandbox, $lifecycle);
    }

    #[Test]
    public function successfulRequestIsBracketedAndCounted(): void
    {
        $service = new StatefulService(['user' => null]);
        $this->sandbox->register('auth', $service);

        $this->cycle->run(
            static function () use ($service): void {
                $service->state = ['user' => 'alice'];
            },
            static function (): void {
                self::fail('error responder must not run');
            },
        );

        self::assertSame(['user' => null], $service->state);
        self::assertSame([WorkerEvent::RequestBegin, WorkerEvent::RequestEnd], $this->hook->events);
        self::assertSame(1, $this->cycle->requestsHandled);
        self::assertSame(0, $this->cycle->requestsFailed);
    }

    #[Group('fail-closed')]
    #[Test]
    public function failedRequestIsLoggedAnsweredAndStillIsolated(): void
    {
        $service = new StatefulService(['user' => null]);
        $this->sandbox->register('auth', $service);
        $responses = 0;

        $this->cycle->run(
            static function () use ($service): void {
                $service->state = ['user' => 'mallory'];

                throw new LogicException('handler exploded');
            },
            static function () use (&$responses): void {
                ++$responses;
            },
        );

        self::assertSame(1, $responses);
        self::assertSame(['user' => null], $service->state);
        self::assertSame(1, $this->cycle->requestsFailed);
        self::assertSame(1, $this->hook->count(WorkerEvent::RequestFailed));
        self::assertCount(1, $this->logger->recordsAt(LogLevel::ERROR));
    }

    #[Group('fail-closed')]
    #[Test]
    public function aRequestWhoseStateCannotBeCapturedNeverReachesTheHandler(): void
    {
        $service = new StatefulService(['user' => null], failOnSnapshot: true);
        $this->sandbox->register('auth', $service);
        $handled = 0;
        $refused = 0;
        $handle = static function () use (&$handled): void {
            ++$handled;
        };
        $respondWithServerError = static function () use (&$refused): void {
            ++$refused;
        };

        $this->cycle->run($handle, $respondWithServerError);

        self::assertSame([0, 1], [$handled, $refused]);
        self::assertSame(1, $this->cycle->requestsFailed);
        self::assertCount(1, $this->logger->recordsAt(LogLevel::ERROR));

        $service->failOnSnapshot = false;
        $this->cycle->run($handle, $respondWithServerError);

        self::assertSame([1, 1], [$handled, $refused], 'the next request is served');
        self::assertSame(['user' => null], $service->state);
    }

    #[Test]
    public function failedRequestsCountTowardServedRequests(): void
    {
        // Regression: v4.0.4 counted only successes toward maxRequests.
        $this->cycle->run(static function (): void {}, static function (): void {});
        $this->cycle->run(static fn() => throw new LogicException(), static function (): void {});

        self::assertSame(2, $this->cycle->requestsServed);
    }

    #[Test]
    public function metricsAverageCoversEveryServedRequest(): void
    {
        $this->cycle->run(static fn() => usleep(2000), static function (): void {});
        $this->cycle->run(static fn() => throw new LogicException(), static function (): void {});

        $metrics = $this->cycle->metrics(DriverType::FrankenPhp);

        self::assertSame(1, $metrics->requestsHandled);
        self::assertSame(1, $metrics->requestsFailed);
        self::assertGreaterThan(0.0, $metrics->avgRequestMs);
        self::assertLessThan(2.5 * 1000, $metrics->avgRequestMs, 'average must be per served request');
    }

    #[Group('fail-closed')]
    #[Test]
    public function requestEndIsEmittedEvenWhenRestoreFails(): void
    {
        $this->sandbox->register('broken', new StatefulService([], failOnRestore: true));

        try {
            $this->cycle->run(static function (): void {}, static function (): void {});
            self::fail('RT_9430 expected');
        } catch (SandboxException $exception) {
            self::assertSame(9430, $exception->getCode());
        }

        self::assertSame(1, $this->hook->count(WorkerEvent::RequestEnd));
    }

    #[Test]
    public function metricsBeforeAnyRequest(): void
    {
        $metrics = $this->cycle->metrics(DriverType::PhpFpm);

        self::assertSame(0.0, $metrics->avgRequestMs);
        self::assertGreaterThanOrEqual(0.0, $metrics->uptimeSeconds);
        self::assertLessThan(60.0, $metrics->uptimeSeconds);
    }

    #[Test]
    public function theAverageAccumulatesEveryRequest(): void
    {
        $this->cycle->run(static fn() => usleep(20_000), static function (): void {});
        $this->cycle->run(static function (): void {}, static function (): void {});

        // (≥ 20 ms + ~0 ms) / 2; keeping only the last duration would give ~0.
        self::assertGreaterThanOrEqual(9.0, $this->cycle->metrics(DriverType::PhpFpm)->avgRequestMs);
    }

    #[Group('fail-closed')]
    #[Test]
    public function aFailingErrorResponseStillRestoresAndEndsTheRequest(): void
    {
        $service = new StatefulService(['user' => null]);
        $this->sandbox->register('auth', $service);

        try {
            $this->cycle->run(
                static function () use ($service): void {
                    $service->state = ['user' => 'mallory'];

                    throw new LogicException('handler down');
                },
                static fn() => throw new RuntimeException('client gone'),
            );
            self::fail('the error response failure propagates');
        } catch (RuntimeException $exception) {
            self::assertSame('client gone', $exception->getMessage());
        }

        self::assertSame(['user' => null], $service->state);
        self::assertSame(1, $this->cycle->requestsFailed);
        self::assertSame(1, $this->hook->count(WorkerEvent::RequestEnd));
    }

    #[Group('fail-closed')]
    #[Test]
    public function aServiceBuiltDuringAFailedRequestIsIsolatedFromTheNextOne(): void
    {
        $service = new StatefulService(['tenant' => null]);
        $seen = 'not read';

        $this->cycle->run(
            function () use ($service): void {
                $this->sandbox->register('tenant', $service);
                $service->state = ['tenant' => 'acme'];

                throw new LogicException('handler exploded');
            },
            static function (): void {},
        );
        $this->cycle->run(
            static function () use ($service, &$seen): void {
                $seen = $service->state['tenant'];
            },
            static function (): void {},
        );

        self::assertNull($seen);
    }
}
