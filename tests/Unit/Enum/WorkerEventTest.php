<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Enum;

use KaririCode\Runtime\Enum\WorkerEvent;
use PHPUnit\Framework\TestCase;

final class WorkerEventTest extends TestCase
{
    public function testTerminalEventsAreNotContinuations(): void
    {
        $this->assertFalse(WorkerEvent::Stopping->isContinuation());
        $this->assertFalse(WorkerEvent::MemoryLimitExceeded->isContinuation());
    }

    public function testRequestEventsAreContinuations(): void
    {
        foreach ([WorkerEvent::Started, WorkerEvent::RequestBegin, WorkerEvent::RequestEnd, WorkerEvent::RequestFailed] as $event) {
            $this->assertTrue($event->isContinuation(), $event->name);
        }
    }

    public function testValuesAreStableObservabilityLabels(): void
    {
        $this->assertSame('worker.request_failed', WorkerEvent::RequestFailed->value);
        $this->assertSame('worker.memory_limit_exceeded', WorkerEvent::MemoryLimitExceeded->value);
    }
}
