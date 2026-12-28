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
 * captures before each request, or when the service is registered during
 * one, and puts back after it, in a worker that serves many requests.
 *
 * Preconditions: snapshot() captures only what a request may change
 * (tenant, identity, locale), never caches or pools meant to persist;
 * restore() accepts the snapshot the same service produced, or the one of
 * the service it replaced under its identifier.
 *
 * Thread-safety: called by the worker, one request at a time (ADR-006).
 *
 * Side effects: restore() overwrites the service's request state.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Contract\Sandboxable;
 * use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
 * use KaririCode\Runtime\Core\Sandbox\SandboxSnapshot;
 *
 * $tenant = new class implements Sandboxable {
 *     public string $current = 'acme';
 *
 *     public function snapshot(): SandboxSnapshot
 *     {
 *         return SandboxSnapshot::capture('tenant', ['current' => $this->current]);
 *     }
 *
 *     public function restore(SandboxSnapshot $snapshot): void
 *     {
 *         $this->current = $snapshot->state['current'];
 *     }
 * };
 * $sandbox = new RequestSandbox();
 * $sandbox->register('tenant', $tenant);
 *
 * $snapshots = $sandbox->before();
 * $tenant->current = 'globex';   // what one request changed
 * $sandbox->after($snapshots);
 *
 * assert($tenant->current === 'acme');
 * ```
 *
 * References: ADR-002, ADR-012; SPEC-001 §5; Spec V4.3.3 §5. ARFA 1.3 P1:
 * request state as an explicit value.
 *
 * @api
 */
interface Sandboxable
{
    /**
     * Captures the service's current state, before a request begins or
     * when the service is registered during one.
     */
    public function snapshot(): SandboxSnapshot;

    /**
     * Restores service state from the snapshot of the request that ends.
     * Must be idempotent — safe to call multiple times.
     */
    public function restore(SandboxSnapshot $snapshot): void;
}
