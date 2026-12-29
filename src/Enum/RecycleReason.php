<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Enum;

// ── RecycleReason ────────────────────────────────────────────────────
// Why a worker decided to stop serving and let its process manager
// start a fresh one. Pure enum: the value never leaves the process
// (logs carry the case name).
// ─────────────────────────────────────────────────────────────────────

/**
 * Says why a worker stopped serving so that its process manager starts a
 * fresh one.
 *
 * Preconditions: chosen by WorkerConfig::recycleReason() after a response.
 *
 * Thread-safety: an enum; immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Enum\DriverType;
 * use KaririCode\Runtime\Enum\RecycleReason;
 * use KaririCode\Runtime\ValueObject\WorkerConfig;
 *
 * $config = new WorkerConfig(DriverType::RoadRunner, maxRequests: 100, memoryLimitMb: 64);
 *
 * assert($config->recycleReason(100, 1_048_576) === RecycleReason::MaxRequests);
 * assert($config->recycleReason(1, 80 * 1_048_576) === RecycleReason::MemoryLimit);
 * assert($config->recycleReason(1, 1_048_576) === null);
 * ```
 *
 * References: ADR-003; SPEC-001 §5. ARFA 1.3 E-003: a pure enum, since
 * the value never leaves the process.
 *
 * @api
 */
enum RecycleReason
{
    /** The worker served WorkerConfig::$maxRequests requests. */
    case MaxRequests;

    /** Real memory usage exceeded WorkerConfig::$memoryLimitMb. */
    case MemoryLimit;
}
