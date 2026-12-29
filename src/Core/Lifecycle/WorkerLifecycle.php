<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Core\Lifecycle;

use Closure;
use KaririCode\Contract\ErrorHandling\ErrorHandler;
use KaririCode\Runtime\Contract\WorkerLifecycleHook;
use KaririCode\Runtime\Enum\RecycleReason;
use KaririCode\Runtime\Enum\WorkerEvent;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

// ── WorkerLifecycle ──────────────────────────────────────────────────
// Observability channel of a worker (ARFA P5): lifecycle events for
// hooks, plus structured PSR-3 records for failures and recycling.
//
// Exceptions are logged under the 'exception' context key, the key
// PSR-3 reserves for Throwable objects, so Monolog/Sentry handlers
// capture the stack trace. Nothing here ever reaches the HTTP client.
//
// With an error handler (ADR-009), a failed request is reported through
// it instead, once and under its correlation ID, by the same reporter as
// the failures nothing caught.
//
// A failing hook is logged and skipped: an observability plugin must
// never take request handling down with it. The same holds for the logger
// and the error handler. What they throw is caught, and since records are
// then lost, the first such failure of a worker is named in PHP's error
// log by class and place, without its message (CWE-532).
// ─────────────────────────────────────────────────────────────────────

/**
 * The observability channel of a worker: lifecycle events for the hooks
 * and structured PSR-3 records for failures and recycling.
 *
 * Preconditions: hooks are registered before the worker serves; failures
 * are logged under the 'exception' context key PSR-3 reserves for
 * Throwable objects.
 *
 * Thread-safety: one instance per worker; addHook() mutates it.
 *
 * Side effects: calls the hooks and writes to the logger; a hook that
 * throws is logged and skipped. What the logger or the error handler
 * throws is caught, and the first one is named in PHP's error log.
 * Nothing reaches the HTTP client.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Contract\WorkerLifecycleHook;
 * use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
 * use KaririCode\Runtime\Enum\WorkerEvent;
 *
 * $metrics = new class implements WorkerLifecycleHook {
 *     public int $requests = 0;
 *
 *     public function onWorkerEvent(WorkerEvent $event): void
 *     {
 *         $this->requests += $event === WorkerEvent::RequestEnd ? 1 : 0;
 *     }
 * };
 * $lifecycle = new WorkerLifecycle();
 * $lifecycle->addHook($metrics);
 * $lifecycle->emit(WorkerEvent::RequestBegin);
 * $lifecycle->emit(WorkerEvent::RequestEnd);
 *
 * assert($metrics->requests === 1 && $lifecycle->uptimeSeconds() >= 0.0);
 * ```
 *
 * References: SPEC-001 §8; PSR-3 §1.3 (exceptions in context). ARFA 1.3
 * P5: observable lifecycle.
 *
 * @see https://www.php-fig.org/psr/psr-3/
 *
 * @api
 */
final class WorkerLifecycle
{
    /** @var list<WorkerLifecycleHook> */
    private array $hooks = [];

    /** Monotonic start time in nanoseconds (hrtime). */
    private readonly int $startNs;

    private ?ErrorHandler $errorHandler = null;

    /** Whether PHP's error log already names a failure of the logger or the error handler. */
    private bool $lossNamed = false;

    public function __construct(
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $this->startNs = hrtime(true);
    }

    public function addHook(WorkerLifecycleHook $hook): void
    {
        $this->hooks[] = $hook;
    }

    public function emit(WorkerEvent $event): void
    {
        try {
            $this->logger->debug('KaririCode\Runtime worker event', [
                'event' => $event->value,
                'uptime' => $this->uptimeSeconds(),
            ]);
        } catch (Throwable $failure) {
            $this->nameLoss($failure);
        }

        foreach ($this->hooks as $hook) {
            try {
                $hook->onWorkerEvent($event);
            } catch (Throwable $exception) {
                $this->record(fn() => $this->logger->error('WorkerLifecycleHook failed', [
                    'hook' => $hook::class,
                    'event' => $event->value,
                    'exception' => $exception,
                ]));
            }
        }
    }

    /**
     * Reports each failed request through the process-level net, once and
     * under its correlation ID, in place of the PSR-3 error record (ADR-009).
     */
    public function useErrorHandler(ErrorHandler $errorHandler): void
    {
        $this->errorHandler = $errorHandler;
    }

    /** The request handler threw; the client received a generic 500. */
    public function requestFailed(Throwable $exception): void
    {
        $this->reportRequestFailure($exception);
    }

    /** Reports once and returns only the incident ID for the current request (ADR-013). */
    public function reportRequestFailure(Throwable $exception): ?string
    {
        $id = null;

        try {
            if ($this->errorHandler === null) {
                $this->logger->error('Unhandled exception while handling a request', [
                    'exception' => $exception,
                ]);
            } else {
                $id = $this->errorHandler->report($exception)->correlationId;
            }
        } catch (Throwable $failure) {
            $this->nameLoss($failure);
        }

        $this->emit(WorkerEvent::RequestFailed);

        return $id;
    }

    /** The server delivered a request that could not be decoded (400). */
    public function requestRejected(Throwable $exception): void
    {
        $this->record(fn() => $this->logger->warning('Malformed request rejected before reaching the handler', [
            'exception' => $exception,
        ]));
    }

    /** The worker stops serving so its process manager can replace it. */
    public function recycling(RecycleReason $reason): void
    {
        $this->record(fn() => $this->logger->info('Worker recycling', [
            'reason' => $reason->name,
            'memory_bytes' => memory_get_usage(true),
            'uptime' => $this->uptimeSeconds(),
        ]));

        if ($reason === RecycleReason::MemoryLimit) {
            $this->emit(WorkerEvent::MemoryLimitExceeded);
        }
    }

    public function uptimeSeconds(): float
    {
        return (hrtime(true) - $this->startNs) / 1_000_000_000;
    }

    /**
     * @param Closure(): void $write a call to the logger or the error handler
     */
    private function record(Closure $write): void
    {
        try {
            $write();
        } catch (Throwable $failure) {
            $this->nameLoss($failure);
        }
    }

    private function nameLoss(Throwable $failure): void
    {
        if ($this->lossNamed) {
            return;
        }

        $this->lossNamed = true;

        error_log(sprintf(
            'KaririCode\Runtime: the logger or the error handler threw %s at %s:%d; records of this worker may be missing',
            get_debug_type($failure),
            $failure->getFile(),
            $failure->getLine(),
        ));
    }
}
