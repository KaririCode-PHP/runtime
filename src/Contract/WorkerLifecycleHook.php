<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Contract;

use KaririCode\Runtime\Enum\WorkerEvent;

// ── WorkerLifecycleHook ──────────────────────────────────────────────
// Observer of worker lifecycle events (metrics, tracing, APM flushes).
//
// Hooks run synchronously on the request path and must be cheap. A
// hook that throws is logged and skipped; it cannot stop the worker.
// Exception details for RequestFailed are delivered through the PSR-3
// logger ('exception' context key), not through this interface.
// ─────────────────────────────────────────────────────────────────────

interface WorkerLifecycleHook
{
    public function onWorkerEvent(WorkerEvent $event): void;
}
