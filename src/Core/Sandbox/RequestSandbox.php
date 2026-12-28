<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Core\Sandbox;

use KaririCode\Runtime\Contract\Sandboxable;
use KaririCode\Runtime\Exception\SandboxException;
use Throwable;

// ── RequestSandbox ───────────────────────────────────────────────────
// Snapshot/restore isolation for stateful services in a persistent
// worker: before() captures every registered service, after() restores
// them, so state mutated by one request never reaches the next.
//
// Concurrency precondition: requests in one process must run strictly
// one after another. Snapshots are process-global, so interleaved
// requests (e.g. Swoole coroutines) would restore each other's state —
// the Swoole driver therefore disables enable_coroutine (ADR-006).
//
// after() restores every service even when one fails, then throws
// RT_9430 naming all failures: a partially restored worker must not
// serve another request, and the exception ends it.
// ─────────────────────────────────────────────────────────────────────

/**
 * Isolates request state in a persistent worker: before() snapshots every
 * registered Sandboxable service and after() restores them all, so state
 * one request changes never reaches the next.
 *
 * Preconditions: requests run strictly one after another in the process
 * (ADR-006); an identifier names one service, and registering it again
 * replaces that service. Register services before the worker serves: one
 * registered during a request is not restored after it.
 *
 * Thread-safety: process-wide; not for interleaved requests such as
 * Swoole coroutines.
 *
 * Side effects: after() calls restore() on every service, then raises
 * SandboxException (RT_9430) naming each failure.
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
 * $snapshots = $sandbox->before();
 * $tenant->current = 'globex';
 * $sandbox->after($snapshots);
 *
 * assert($tenant->current === 'acme' && $sandbox->cyclesCompleted === 1);
 * assert($sandbox->serviceIds === ['tenant']);
 * ```
 *
 * References: ADR-002, ADR-006; SPEC-001 §5. ARFA 1.3 P1: request state
 * as explicit values.
 *
 * @api
 */
final class RequestSandbox
{
    /** @var array<string, Sandboxable> */
    private array $services = [];

    /** Completed before()/after() cycles — a cheap liveness counter. */
    public private(set) int $cyclesCompleted = 0;

    /** @var list<string> */
    public array $serviceIds {
        get => array_keys($this->services);
    }

    public function register(string $id, Sandboxable $service): void
    {
        $this->services[$id] = $service;
    }

    public function unregister(string $id): void
    {
        unset($this->services[$id]);
    }

    /**
     * Captures the state of every registered service.
     *
     * @return array<string, SandboxSnapshot>
     */
    public function before(): array
    {
        $snapshots = [];

        foreach ($this->services as $id => $service) {
            $snapshots[$id] = $service->snapshot();
        }

        return $snapshots;
    }

    /**
     * Restores every service captured by before(). Services unregistered
     * during the request are skipped; services registered during the
     * request have no snapshot and are left untouched.
     *
     * @param array<string, SandboxSnapshot> $snapshots
     *
     * @throws SandboxException RT_9430 after attempting every restore
     */
    public function after(array $snapshots): void
    {
        $failedIds = [];
        $firstFailure = null;

        foreach ($snapshots as $id => $snapshot) {
            $service = $this->services[$id] ?? null;

            if ($service === null) {
                continue;
            }

            try {
                $service->restore($snapshot);
            } catch (Throwable $failure) {
                $failedIds[] = $id;
                $firstFailure ??= $failure;
            }
        }

        ++$this->cyclesCompleted;

        if ($firstFailure !== null) {
            throw SandboxException::restoreFailed($failedIds, $firstFailure);
        }
    }
}
