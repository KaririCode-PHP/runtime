<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Lifecycle;

use KaririCode\Runtime\Contract\WorkerLifecycleHook;
use KaririCode\Runtime\Enum\RecycleReason;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Tests\Fixture\RecordingHook;
use KaririCode\Runtime\Tests\Fixture\RecordingLogger;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

final class WorkerLifecycleTest extends TestCase
{
    public function testEmitReachesEveryHook(): void
    {
        $lifecycle = new WorkerLifecycle();
        $first = new RecordingHook();
        $second = new RecordingHook();
        $lifecycle->addHook($first);
        $lifecycle->addHook($second);

        $lifecycle->emit(WorkerEvent::Started);

        $this->assertSame([WorkerEvent::Started], $first->events);
        $this->assertSame([WorkerEvent::Started], $second->events);
    }

    public function testFailingHookIsLoggedAndDoesNotStopOthers(): void
    {
        $logger = new RecordingLogger();
        $lifecycle = new WorkerLifecycle($logger);
        $lifecycle->addHook(new class () implements WorkerLifecycleHook {
            public function onWorkerEvent(WorkerEvent $event): void
            {
                throw new LogicException('hook broke');
            }
        });
        $survivor = new RecordingHook();
        $lifecycle->addHook($survivor);

        $lifecycle->emit(WorkerEvent::RequestBegin);

        $this->assertSame([WorkerEvent::RequestBegin], $survivor->events);
        $errors = $logger->recordsAt(LogLevel::ERROR);
        $this->assertCount(1, $errors);
        $this->assertInstanceOf(LogicException::class, $errors[0]['context']['exception']);
    }

    public function testRequestFailedLogsTheExceptionUnderThePsr3Key(): void
    {
        // Regression: v4.0.4 swallowed request exceptions entirely.
        $logger = new RecordingLogger();
        $hook = new RecordingHook();
        $lifecycle = new WorkerLifecycle($logger);
        $lifecycle->addHook($hook);
        $exception = new LogicException('boom');

        $lifecycle->requestFailed($exception);

        $errors = $logger->recordsAt(LogLevel::ERROR);
        $this->assertCount(1, $errors);
        $this->assertSame($exception, $errors[0]['context']['exception']);
        $this->assertSame([WorkerEvent::RequestFailed], $hook->events);
    }

    public function testMemoryRecycleEmitsMemoryLimitExceeded(): void
    {
        $logger = new RecordingLogger();
        $hook = new RecordingHook();
        $lifecycle = new WorkerLifecycle($logger);
        $lifecycle->addHook($hook);

        $lifecycle->recycling(RecycleReason::MemoryLimit);
        $lifecycle->recycling(RecycleReason::MaxRequests);

        $this->assertSame([WorkerEvent::MemoryLimitExceeded], $hook->events);
        $this->assertCount(2, $logger->recordsAt(LogLevel::INFO));
    }

    public function testUptimeIsMonotonic(): void
    {
        $lifecycle = new WorkerLifecycle();
        $first = $lifecycle->uptimeSeconds();

        $this->assertGreaterThanOrEqual($first, $lifecycle->uptimeSeconds());
    }
}
