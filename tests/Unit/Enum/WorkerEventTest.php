<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Enum;

use KaririCode\Runtime\Enum\WorkerEvent;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WorkerEventTest extends TestCase
{
    #[Test]
    public function terminalEventsAreNotContinuations(): void
    {
        self::assertFalse(WorkerEvent::Stopping->isContinuation());
        self::assertFalse(WorkerEvent::MemoryLimitExceeded->isContinuation());
    }

    #[Test]
    public function requestEventsAreContinuations(): void
    {
        foreach ([WorkerEvent::Started, WorkerEvent::RequestBegin, WorkerEvent::RequestEnd, WorkerEvent::RequestFailed] as $event) {
            self::assertTrue($event->isContinuation(), $event->name);
        }
    }

    #[Test]
    public function valuesAreStableObservabilityLabels(): void
    {
        self::assertSame('worker.request_failed', WorkerEvent::RequestFailed->value);
        self::assertSame('worker.memory_limit_exceeded', WorkerEvent::MemoryLimitExceeded->value);
    }
}
