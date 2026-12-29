<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Core\Lifecycle;

use Closure;
use KaririCode\Contract\ErrorHandling\ErrorHandler;
use KaririCode\Runtime\Contract\WorkerLifecycleHook;
use KaririCode\Runtime\Enum\RecycleReason;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Tests\Fixture\RecordingErrorHandler;
use KaririCode\Runtime\Tests\Fixture\RecordingHook;
use KaririCode\Runtime\Tests\Fixture\RecordingLogger;
use KaririCode\Runtime\Tests\Fixture\ThrowingLogger;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use RuntimeException;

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

    #[Group('fail-closed')]
    #[Test]
    public function aLoggerThatThrowsReachesNeitherTheHooksNorTheCaller(): void
    {
        $logger = new ThrowingLogger();
        $hook = new RecordingHook();
        $lifecycle = new WorkerLifecycle($logger);
        $lifecycle->addHook(new class implements WorkerLifecycleHook {
            public function onWorkerEvent(WorkerEvent $event): void
            {
                throw new LogicException('hook broke');
            }
        });
        $lifecycle->addHook($hook);

        $first = $this->errorLogOf(static function () use ($lifecycle): void {
            $lifecycle->requestRejected(new LogicException('bad frame'));
        });
        $later = $this->errorLogOf(static function () use ($lifecycle): void {
            $lifecycle->requestFailed(new LogicException('boom'));
            $lifecycle->recycling(RecycleReason::MemoryLimit);
        });

        self::assertSame([WorkerEvent::RequestFailed, WorkerEvent::MemoryLimitExceeded], $hook->events);
        self::assertSame(7, $logger->attempts, 'a record that fails does not stop the next one');
        self::assertCount(1, $first);
        self::assertStringContainsString('RuntimeException at ' . dirname(__DIR__, 3) . '/Fixture/ThrowingLogger.php:23', $first[0]);
        self::assertStringNotContainsString('acme', $first[0], 'the message can hold application data');
        self::assertSame([], $later, 'PHP\'s error log says it once, not for every record');
    }

    #[Group('fail-closed')]
    #[Test]
    public function anEventThatCannotBeLoggedStillReachesTheHooksAndIsNamed(): void
    {
        $hook = new RecordingHook();
        $lifecycle = new WorkerLifecycle(new ThrowingLogger());
        $lifecycle->addHook($hook);

        $lines = $this->errorLogOf(static function () use ($lifecycle): void {
            $lifecycle->emit(WorkerEvent::Started);
        });

        self::assertSame([WorkerEvent::Started], $hook->events);
        self::assertCount(1, $lines);
    }

    #[Group('fail-closed')]
    #[Test]
    public function anErrorHandlerThatThrowsDoesNotReachTheCaller(): void
    {
        $errorHandler = self::createStub(ErrorHandler::class);
        $errorHandler->method('report')->willThrowException(new RuntimeException('the reporter is down'));
        $hook = new RecordingHook();
        $lifecycle = new WorkerLifecycle();
        $lifecycle->addHook($hook);
        $lifecycle->useErrorHandler($errorHandler);

        $lines = $this->errorLogOf(static function () use ($lifecycle): void {
            self::assertNull($lifecycle->reportRequestFailure(new LogicException('boom')));
        });

        self::assertSame([WorkerEvent::RequestFailed], $hook->events);
        self::assertCount(1, $lines);
        self::assertStringContainsString('RuntimeException at ' . __FILE__, $lines[0]);
    }

    #[Test]
    public function aLoggerThatWorksLeavesPhpsErrorLogAlone(): void
    {
        $lifecycle = new WorkerLifecycle(new RecordingLogger());

        $lines = $this->errorLogOf(static function () use ($lifecycle): void {
            $lifecycle->emit(WorkerEvent::Started);
            $lifecycle->requestFailed(new LogicException('boom'));
        });

        self::assertSame([], $lines);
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

    /**
     * @param Closure(): void $run
     *
     * @return list<string> the lines PHP's error log received meanwhile
     */
    private function errorLogOf(Closure $run): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'kc-runtime-');
        $previous = ini_set('error_log', $file);

        try {
            $run();
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            self::assertIsArray($lines);

            return $lines;
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($file);
        }
    }
}
