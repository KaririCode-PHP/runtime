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

/**
 * The lifecycle events every driver emits, in a fixed order: Started, then
 * per request RequestBegin, RequestFailed when the handler throws and
 * RequestEnd, then MemoryLimitExceeded when it applies and Stopping.
 *
 * Preconditions: hooks may rely on the order above; the values are the
 * labels written to logs and metrics.
 *
 * Thread-safety: an enum; immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Enum\WorkerEvent;
 *
 * assert(WorkerEvent::RequestEnd->isContinuation());
 * assert(!WorkerEvent::Stopping->isContinuation());   // flush the tracer now
 * assert(WorkerEvent::Started->value === 'worker.started');
 * ```
 *
 * References: SPEC-001 §8; ARFA 1.3 E-003 (backed enum: an observability
 * contract). ARFA 1.3 P5: observable lifecycle.
 *
 * @api
 */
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
        return !in_array(needle: $this, haystack: [self::Stopping, self::MemoryLimitExceeded], strict: true);
    }
}
