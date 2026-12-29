<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Core\Lifecycle;

use Closure;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\ValueObject\RuntimeResult;
use Throwable;

// ── RequestCycle ─────────────────────────────────────────────────────
// The one request bracket shared by every driver:
//
//   RequestBegin → sandbox.before() → handle
//        └─ on Throwable: log (PSR-3) → RequestFailed → generic 500
//   → account duration → sandbox.after() → RequestEnd
//
// Drivers only adapt transport (how a request arrives, how a response
// leaves). Keeping the bracket here makes accounting identical across
// runtimes: every served request, successful or failed, counts toward
// maxRequests and toward the average duration.
//
// RequestEnd is emitted even when sandbox.after() throws RT_9430; the
// exception still propagates and ends the worker.
// ─────────────────────────────────────────────────────────────────────

/**
 * The request bracket every driver shares: RequestBegin, sandbox capture,
 * the handler, a generic 500 on failure, accounting, sandbox restore and
 * RequestEnd, so counts and averages mean the same under every runtime.
 *
 * Preconditions: requests run one after another in the process; the
 * callbacks handle the request and send the generic 500.
 *
 * Thread-safety: one instance per worker; its counters change only inside
 * run().
 *
 * Side effects: emits lifecycle events, logs failures through PSR-3 and
 * restores the sandbox; a failed restore propagates as SandboxException
 * (RT_9430) after RequestEnd.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Core\Lifecycle\RequestCycle;
 * use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
 * use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
 * use KaririCode\Runtime\Exception\RuntimeException;
 *
 * $cycle = new RequestCycle(new RequestSandbox(), new WorkerLifecycle());
 * $status = 200;
 *
 * $cycle->run(
 *     handle: static fn() => throw new RuntimeException('Database is down.'),
 *     respondWithServerError: static function () use (&$status): void {
 *         $status = 500;
 *     },
 * );
 *
 * assert($status === 500 && $cycle->requestsFailed === 1 && $cycle->requestsServed === 1);
 * ```
 *
 * References: ADR-002, ADR-005; SPEC-001 §5. ARFA 1.3 P5: one accounting
 * path.
 *
 * @api
 */
final class RequestCycle
{
    public private(set) int $requestsHandled = 0;

    public private(set) int $requestsFailed = 0;

    public int $requestsServed {
        get => $this->requestsHandled + $this->requestsFailed;
    }

    /** Accumulated request time in nanoseconds (integer: no float drift). */
    private int $busyNs = 0;

    private readonly int $startNs;

    public function __construct(
        private readonly RequestSandbox $sandbox,
        private readonly WorkerLifecycle $lifecycle,
    ) {
        $this->startNs = hrtime(true);
    }

    /**
     * @param Closure(): void $handle converts, dispatches and writes the response
     * @param Closure(): void $respondWithServerError writes a generic 500 without leaking details
     *
     * @throws \KaririCode\Runtime\Exception\SandboxException RT_9430 when state restoration fails
     */
    public function run(Closure $handle, Closure $respondWithServerError): void
    {
        $this->runWithCorrelation($handle, static function (?string $id) use ($respondWithServerError): void {
            $respondWithServerError();
        });
    }

    /**
     * @param Closure(): void $handle converts, dispatches and writes the response
     * @param Closure(?string): void $respondWithServerError receives only this failure's incident ID
     */
    public function runWithCorrelation(Closure $handle, Closure $respondWithServerError): void
    {
        $this->lifecycle->emit(WorkerEvent::RequestBegin);

        $startNs = hrtime(true);
        $snapshots = [];
        $failed = false;

        try {
            $snapshots = $this->sandbox->before();
            $handle();
        } catch (Throwable $exception) {
            $failed = true;
            $respondWithServerError($this->lifecycle->reportRequestFailure($exception));
        } finally {
            $this->record($failed, hrtime(true) - $startNs);

            try {
                $this->sandbox->after($snapshots);
            } finally {
                $this->lifecycle->emit(WorkerEvent::RequestEnd);
            }
        }
    }

    public function metrics(DriverType $driver): RuntimeResult
    {
        $served = $this->requestsServed;

        return new RuntimeResult(
            driver: $driver,
            requestsHandled: $this->requestsHandled,
            requestsFailed: $this->requestsFailed,
            uptimeSeconds: (hrtime(true) - $this->startNs) / 1_000_000_000,
            memoryPeakBytes: memory_get_peak_usage(true),
            avgRequestMs: $served > 0 ? $this->busyNs / ($served * 1_000_000) : 0.0,
        );
    }

    private function record(bool $failed, int $elapsedNs): void
    {
        $this->busyNs += $elapsedNs;

        if ($failed) {
            ++$this->requestsFailed;

            return;
        }

        ++$this->requestsHandled;
    }
}
