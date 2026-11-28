<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

use KaririCode\Runtime\Contract\WorkerLifecycleHook;
use KaririCode\Runtime\Enum\WorkerEvent;

final class RecordingHook implements WorkerLifecycleHook
{
    /** @var list<WorkerEvent> */
    public array $events = [];

    public function onWorkerEvent(WorkerEvent $event): void
    {
        $this->events[] = $event;
    }

    public function count(WorkerEvent $event): int
    {
        return count(array_filter($this->events, static fn (WorkerEvent $e): bool => $e === $event));
    }
}
