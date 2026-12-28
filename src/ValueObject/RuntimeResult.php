<?php

declare(strict_types=1);

namespace KaririCode\Runtime\ValueObject;

use KaririCode\Runtime\Enum\DriverType;

// ── RuntimeResult ────────────────────────────────────────────────────
// Point-in-time metrics for one worker process.
//
// requestsHandled counts successful responses; requestsFailed counts
// requests answered with the generic 500. avgRequestMs is the mean over
// every served request (handled + failed), so both terms share the same
// denominator. uptimeSeconds starts when the worker process was created
// (for Swoole: when the forked worker started, not the master).
// ─────────────────────────────────────────────────────────────────────

/**
 * A point-in-time snapshot of one worker's metrics: requests handled and
 * failed, uptime, peak memory and the mean request time over every served
 * request.
 *
 * Preconditions: built by RequestCycle::metrics() from the worker's own
 * counters.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Enum\DriverType;
 * use KaririCode\Runtime\ValueObject\RuntimeResult;
 *
 * $result = new RuntimeResult(
 *     driver: DriverType::RoadRunner,
 *     requestsHandled: 99,
 *     requestsFailed: 1,
 *     uptimeSeconds: 60.0,
 *     memoryPeakBytes: 8 * 1_048_576,
 *     avgRequestMs: 3.2,
 * );
 *
 * assert($result->totalRequests() === 100 && $result->failureRate() === 0.01);
 * assert($result->memoryPeakMb() === 8.0);
 * ```
 *
 * References: SPEC-001 §8. ARFA 1.3 P5: measurable worker.
 *
 * @api
 */
final readonly class RuntimeResult
{
    public function __construct(
        public DriverType $driver,
        public int $requestsHandled,
        public int $requestsFailed,
        public float $uptimeSeconds,
        public int $memoryPeakBytes,
        public float $avgRequestMs,
    ) {}

    public function totalRequests(): int
    {
        return $this->requestsHandled + $this->requestsFailed;
    }

    /**
     * Ratio of failed requests to all requests, in [0.0, 1.0].
     * Returns 0.0 when the worker has served no requests yet.
     */
    public function failureRate(): float
    {
        $total = $this->totalRequests();

        if ($total === 0) {
            return 0.0;
        }

        return $this->requestsFailed / $total;
    }

    public function memoryPeakMb(): float
    {
        return round($this->memoryPeakBytes / 1_048_576, 2);
    }
}
