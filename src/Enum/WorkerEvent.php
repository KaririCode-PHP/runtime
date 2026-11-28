<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Enum;

// ── WorkerEvent ──────────────────────────────────────────────────────
// Lifecycle events emitted by every driver to WorkerLifecycleHook.
//
// Backed enum — ARFA 1.3 E-003 justification: the values are written to
// structured logs and used as metric/trace labels by hooks, i.e. an
// external observability contract that must stay stable.
//
// Emission order for one worker:
//   Started → (RequestBegin → [RequestFailed] → RequestEnd)* →
//   [MemoryLimitExceeded] → Stopping
// ─────────────────────────────────────────────────────────────────────

enum WorkerEvent: string
{
    case Started = 'worker.started';
    case RequestBegin = 'worker.request_begin';
    case RequestEnd = 'worker.request_end';
    case RequestFailed = 'worker.request_failed';
    case MemoryLimitExceeded = 'worker.memory_limit_exceeded';
    case Stopping = 'worker.stopping';

    /** False for the events after which the worker serves no more requests. */
    public function isContinuation(): bool
    {
        return !in_array($this, [self::Stopping, self::MemoryLimitExceeded], true);
    }
}
