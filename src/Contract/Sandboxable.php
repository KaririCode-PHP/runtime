<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Contract;

use KaririCode\Runtime\Sandbox\SandboxSnapshot;

// ── Sandboxable ──────────────────────────────────────────────────────
// A stateful service whose request-scoped state RequestSandbox must
// reset between requests in a persistent worker.
//
// Implementations capture only what a request may change (current
// tenant, identity, locale…), not caches that are meant to persist.
// ─────────────────────────────────────────────────────────────────────

interface Sandboxable
{
    /**
     * Captures the service's current state before a request begins.
     */
    public function snapshot(): SandboxSnapshot;

    /**
     * Restores service state from a snapshot captured before the request.
     * Must be idempotent — safe to call multiple times.
     */
    public function restore(SandboxSnapshot $snapshot): void;
}
