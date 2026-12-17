<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Contract;

use KaririCode\Runtime\Core\Sandbox\SandboxSnapshot;

// ── Sandboxable ──────────────────────────────────────────────────────
// A stateful service whose request-scoped state RequestSandbox must
// reset between requests in a persistent worker.
//
// Implementations capture only what a request may change (current
// tenant, identity, locale…), not caches that are meant to persist.
// ─────────────────────────────────────────────────────────────────────

/**
 * The port of a service whose request-scoped state the RequestSandbox
 * captures before each request and puts back after it, in a worker that
 * serves many requests.
 *
 * Preconditions: snapshot() captures only what a request may change
 * (tenant, identity, locale), never caches or pools meant to persist;
 * restore() accepts the snapshot the same service produced.
 *
 * Thread-safety: called by the worker between requests, one request at a
 * time (ADR-006).
 *
 * Side effects: restore() overwrites the service's request state.
 *
 * Example:
 *
 *     $runtime->sandbox->register('tenant', $tenantRegistry); // implements Sandboxable
 *
 * References: ADR-002; SPEC-001 §5; Spec V4.3.3 §5. ARFA 1.3 P1: request
 * state as an explicit value.
 *
 * @api
 */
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
