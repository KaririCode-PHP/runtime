<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Enum;

// ── RecycleReason ────────────────────────────────────────────────────
// Why a worker decided to stop serving and let its process manager
// start a fresh one. Pure enum: the value never leaves the process
// (logs carry the case name).
// ─────────────────────────────────────────────────────────────────────

enum RecycleReason
{
    /** The worker served WorkerConfig::$maxRequests requests. */
    case MaxRequests;

    /** Real memory usage exceeded WorkerConfig::$memoryLimitMb. */
    case MemoryLimit;
}
