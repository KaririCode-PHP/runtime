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

final readonly class RuntimeResult
{
    public function __construct(
        public DriverType $driver,
        public int $requestsHandled,
        public int $requestsFailed,
        public float $uptimeSeconds,
        public int $memoryPeakBytes,
        public float $avgRequestMs,
    ) {
    }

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
