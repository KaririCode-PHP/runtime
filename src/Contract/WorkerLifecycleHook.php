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

/**
 * The port of an observer of a worker's lifecycle events: metrics, traces,
 * APM flushes.
 *
 * Preconditions: onWorkerEvent() is cheap and returns quickly; failure
 * details arrive through the PSR-3 logger, not here.
 *
 * Thread-safety: called synchronously on the request path of one worker.
 *
 * Side effects: those of the hook; a hook that throws is logged and
 * skipped, and cannot stop the worker.
 *
 * Example:
 *
 *     $runtime->addLifecycleHook(new class implements WorkerLifecycleHook {
 *         public function onWorkerEvent(WorkerEvent $event): void { error_log($event->value); }
 *     });
 *
 * References: SPEC-001 §8; Spec V4.3.3 §5. ARFA 1.3 P5: observable
 * lifecycle.
 *
 * @api
 */
interface WorkerLifecycleHook
{
    public function onWorkerEvent(WorkerEvent $event): void;
}
