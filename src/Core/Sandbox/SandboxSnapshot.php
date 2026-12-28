<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Core\Sandbox;

use DateTimeImmutable;

// ── SandboxSnapshot ──────────────────────────────────────────────────
// Immutable capture of one service's state, taken before a request, or
// when the service is registered during one (ADR-012), and handed back
// to that service's restore() afterwards.
//
// Public API consumed by other components implementing Sandboxable
// (e.g. the tenancy registry); its shape is kept stable.
// ─────────────────────────────────────────────────────────────────────

/**
 * One service's state, captured before a request, or when the service is
 * registered during one, and handed back to its restore() after it.
 *
 * Preconditions: the state holds what the service needs to restore itself;
 * its shape is the service's own.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Core\Sandbox\SandboxSnapshot;
 *
 * $snapshot = SandboxSnapshot::capture('tenant', ['current' => 'acme']);
 *
 * assert($snapshot->serviceId === 'tenant' && $snapshot->state === ['current' => 'acme']);
 * ```
 *
 * References: ADR-002; SPEC-001 §3. ARFA 1.3 P1: immutable value.
 *
 * @api
 */
final readonly class SandboxSnapshot
{
    /**
     * @param array<string, mixed> $state
     */
    public function __construct(
        public string $serviceId,
        public array $state,
        public DateTimeImmutable $capturedAt,
    ) {}

    /**
     * @param array<string, mixed> $state
     */
    public static function capture(string $serviceId, array $state): self
    {
        return new self(
            serviceId: $serviceId,
            state: $state,
            capturedAt: new DateTimeImmutable(),
        );
    }
}
