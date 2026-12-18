<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Core\Lifecycle;

use KaririCode\Runtime\Contract\WorkerLifecycleHook;
use KaririCode\Runtime\Enum\RecycleReason;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Tests\Fixture\RecordingErrorHandler;
use KaririCode\Runtime\Tests\Fixture\RecordingHook;
use KaririCode\Runtime\Tests\Fixture\RecordingLogger;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

final class WorkerLifecycleTest extends TestCase
{
    #[Test]
    public function emitReachesEveryHook(): void
    {
        $lifecycle = new WorkerLifecycle();
        $first = new RecordingHook();
        $second = new RecordingHook();
        $lifecycle->addHook($first);
        $lifecycle->addHook($second);

        $lifecycle->emit(WorkerEvent::Started);

        self::assertSame([WorkerEvent::Started], $first->events);
        self::assertSame([WorkerEvent::Started], $second->events);
    }

    #[Test]
    public function failingHookIsLoggedAndDoesNotStopOthers(): void
    {
        $logger = new RecordingLogger();
        $lifecycle = new WorkerLifecycle($logger);
        $lifecycle->addHook(new class implements WorkerLifecycleHook {
            public function onWorkerEvent(WorkerEvent $event): void
            {
                throw new LogicException('hook broke');
            }
        });
        $survivor = new RecordingHook();
        $lifecycle->addHook($survivor);

        $lifecycle->emit(WorkerEvent::RequestBegin);

        self::assertSame([WorkerEvent::RequestBegin], $survivor->events);
        $errors = $logger->recordsAt(LogLevel::ERROR);
        self::assertCount(1, $errors);
        self::assertInstanceOf(LogicException::class, $errors[0]['context']['exception']);
        $hook = $errors[0]['context']['hook'];
        self::assertIsString($hook);
        self::assertStringStartsWith(WorkerLifecycleHook::class . '@anonymous', $hook);
        self::assertSame('worker.request_begin', $errors[0]['context']['event']);
    }

    #[Test]
    public function requestFailedLogsTheExceptionUnderThePsr3Key(): void
    {
        // Regression: v4.0.4 swallowed request exceptions entirely.
        $logger = new RecordingLogger();
        $hook = new RecordingHook();
        $lifecycle = new WorkerLifecycle($logger);
        $lifecycle->addHook($hook);
        $exception = new LogicException('boom');

        $lifecycle->requestFailed($exception);

        $errors = $logger->recordsAt(LogLevel::ERROR);
        self::assertCount(1, $errors);
        self::assertSame($exception, $errors[0]['context']['exception']);
        self::assertSame([WorkerEvent::RequestFailed], $hook->events);
    }

    #[Test]
    public function withAnErrorHandlerAFailedRequestIsReportedThroughItInsteadOfLogged(): void
    {
        $logger = new RecordingLogger();
        $hook = new RecordingHook();
        $errors = new RecordingErrorHandler();
        $lifecycle = new WorkerLifecycle($logger);
        $lifecycle->addHook($hook);
        $lifecycle->useErrorHandler($errors);
        $exception = new LogicException('connection to db.internal refused');

        $lifecycle->requestFailed($exception);

        self::assertSame([$exception], $errors->reported, 'reported once, through the net');
        self::assertSame([], $logger->recordsAt(LogLevel::ERROR), 'not logged a second time');
        self::assertSame([WorkerEvent::RequestFailed], $hook->events);
        self::assertSame(0, $errors->installations, 'the runtime installs it, not the lifecycle');
    }

    #[Test]
    public function anErrorHandlerLeavesRejectedRequestsAndHookFailuresToTheLogger(): void
    {
        $logger = new RecordingLogger();
        $errors = new RecordingErrorHandler();
        $lifecycle = new WorkerLifecycle($logger);
        $lifecycle->useErrorHandler($errors);
        $lifecycle->addHook(new class implements WorkerLifecycleHook {
            public function onWorkerEvent(WorkerEvent $event): void
            {
                throw new LogicException('hook broke');
            }
        });

        $lifecycle->requestRejected(new LogicException('bad frame'));
        $lifecycle->emit(WorkerEvent::Started);

        self::assertSame([], $errors->reported);
        self::assertCount(1, $logger->recordsAt(LogLevel::WARNING));
        self::assertCount(1, $logger->recordsAt(LogLevel::ERROR));
    }

    #[Test]
    public function memoryRecycleEmitsMemoryLimitExceeded(): void
    {
        $logger = new RecordingLogger();
        $hook = new RecordingHook();
        $lifecycle = new WorkerLifecycle($logger);
        $lifecycle->addHook($hook);

        $lifecycle->recycling(RecycleReason::MemoryLimit);
        $lifecycle->recycling(RecycleReason::MaxRequests);

        self::assertSame([WorkerEvent::MemoryLimitExceeded], $hook->events);
        self::assertCount(2, $logger->recordsAt(LogLevel::INFO));
    }

    #[Test]
    public function uptimeIsMonotonic(): void
    {
        $lifecycle = new WorkerLifecycle();
        $first = $lifecycle->uptimeSeconds();

        self::assertGreaterThanOrEqual($first, $lifecycle->uptimeSeconds());
    }

    #[Test]
    public function everyEventIsLoggedAtDebugWithItsLabelAndUptime(): void
    {
        $logger = new RecordingLogger();

        (new WorkerLifecycle($logger))->emit(WorkerEvent::Started);

        $debug = $logger->recordsAt(LogLevel::DEBUG);
        self::assertCount(1, $debug);
        self::assertSame('worker.started', $debug[0]['context']['event']);
        self::assertIsFloat($debug[0]['context']['uptime']);
    }

    #[Test]
    public function rejectedRequestLogsTheExceptionUnderThePsr3Key(): void
    {
        $logger = new RecordingLogger();
        $malformed = new LogicException('bad frame');

        (new WorkerLifecycle($logger))->requestRejected($malformed);

        $warnings = $logger->recordsAt(LogLevel::WARNING);
        self::assertCount(1, $warnings);
        self::assertSame($malformed, $warnings[0]['context']['exception']);
    }

    #[Test]
    public function recyclingLogsTheReasonMemoryAndUptime(): void
    {
        $logger = new RecordingLogger();

        (new WorkerLifecycle($logger))->recycling(RecycleReason::MaxRequests);

        $info = $logger->recordsAt(LogLevel::INFO);
        self::assertCount(1, $info);
        self::assertSame('MaxRequests', $info[0]['context']['reason']);
        self::assertIsInt($info[0]['context']['memory_bytes']);
        self::assertIsFloat($info[0]['context']['uptime']);
    }

    #[Test]
    public function uptimeCountsSecondsSinceCreation(): void
    {
        $lifecycle = new WorkerLifecycle();
        usleep(10_000);
        $uptime = $lifecycle->uptimeSeconds();

        self::assertGreaterThanOrEqual(0.009, $uptime);
        self::assertLessThan(60.0, $uptime);
    }
}
