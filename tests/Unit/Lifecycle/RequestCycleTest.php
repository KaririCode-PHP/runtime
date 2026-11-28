<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Lifecycle;

use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Exception\RuntimeException;
use KaririCode\Runtime\Lifecycle\RequestCycle;
use KaririCode\Runtime\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Sandbox\RequestSandbox;
use KaririCode\Runtime\Tests\Fixture\RecordingHook;
use KaririCode\Runtime\Tests\Fixture\RecordingLogger;
use KaririCode\Runtime\Tests\Fixture\StatefulService;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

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

    public function testSuccessfulRequestIsBracketedAndCounted(): void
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

        $this->assertSame(['user' => null], $service->state);
        $this->assertSame([WorkerEvent::RequestBegin, WorkerEvent::RequestEnd], $this->hook->events);
        $this->assertSame(1, $this->cycle->requestsHandled);
        $this->assertSame(0, $this->cycle->requestsFailed);
    }

    public function testFailedRequestIsLoggedAnsweredAndStillIsolated(): void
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

        $this->assertSame(1, $responses);
        $this->assertSame(['user' => null], $service->state);
        $this->assertSame(1, $this->cycle->requestsFailed);
        $this->assertSame(1, $this->hook->count(WorkerEvent::RequestFailed));
        $this->assertCount(1, $this->logger->recordsAt(LogLevel::ERROR));
    }

    public function testFailedRequestsCountTowardServedRequests(): void
    {
        // Regression: v4.0.4 counted only successes toward maxRequests.
        $this->cycle->run(static function (): void {
        }, static function (): void {
        });
        $this->cycle->run(static fn () => throw new LogicException(), static function (): void {
        });

        $this->assertSame(2, $this->cycle->requestsServed);
    }

    public function testMetricsAverageCoversEveryServedRequest(): void
    {
        $this->cycle->run(static fn () => usleep(2000), static function (): void {
        });
        $this->cycle->run(static fn () => throw new LogicException(), static function (): void {
        });

        $metrics = $this->cycle->metrics(DriverType::FrankenPhp);

        $this->assertSame(1, $metrics->requestsHandled);
        $this->assertSame(1, $metrics->requestsFailed);
        $this->assertGreaterThan(0.0, $metrics->avgRequestMs);
        $this->assertLessThan(2.5 * 1000, $metrics->avgRequestMs, 'average must be per served request');
    }

    public function testRequestEndIsEmittedEvenWhenRestoreFails(): void
    {
        $this->sandbox->register('broken', new StatefulService([], failOnRestore: true));

        try {
            $this->cycle->run(static function (): void {
            }, static function (): void {
            });
            $this->fail('RT-9130 expected');
        } catch (RuntimeException $exception) {
            $this->assertSame(9130, $exception->getCode());
        }

        $this->assertSame(1, $this->hook->count(WorkerEvent::RequestEnd));
    }
}
