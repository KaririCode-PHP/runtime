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
// A container may build and register a service during a request. While
// the request is open, register() captures the service at once and
// after() restores it with the others; otherwise the next before()
// would take what this request left as the clean state (ADR-012).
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
 * registered Sandboxable service and after() restores them all, those
 * registered during the request included, so state one request changes
 * never reaches the next.
 *
 * Preconditions: requests run strictly one after another in the process
 * (ADR-006), each between one before() and one after(); an identifier names
 * one service, and registering it again replaces that service. Register a
 * service once it is built and before it holds request state: what it held
 * before it was registered is taken as clean and restored after every
 * request.
 *
 * Thread-safety: process-wide; not for interleaved requests such as
 * Swoole coroutines.
 *
 * Side effects: register() calls the service's snapshot() while a request
 * is open; after() calls restore() on every service, then raises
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
 *
 * // A service the container builds during a request is isolated too.
 * $locale = clone $tenant;
 * $snapshots = $sandbox->before();
 * $sandbox->register('locale', $locale);
 * $locale->current = 'globex';
 * $sandbox->after($snapshots);
 *
 * assert($locale->current === 'acme');
 * ```
 *
 * References: ADR-002, ADR-006, ADR-012; SPEC-001 §5. ARFA 1.3 P1: request state
 * as explicit values.
 *
 * @api
 */
final class RequestSandbox
{
    /** @var array<string, Sandboxable> */
    private array $services = [];

    /** True between before() and after(). */
    private bool $requestOpen = false;

    /** @var array<string, SandboxSnapshot> of the services registered during the open request */
    private array $lateSnapshots = [];

    /** Completed before()/after() cycles — a cheap liveness counter. */
    public private(set) int $cyclesCompleted = 0;

    /** @var list<string> */
    public array $serviceIds {
        get => array_keys($this->services);
    }

    /**
     * Adds a service, or replaces the one under the same identifier. While
     * a request is open its state is captured at once, for after() to
     * restore; the first snapshot of an identifier in a request stays, so
     * registering a service again cannot make this request's state the
     * clean one. A failure of snapshot() propagates and the service is not
     * registered.
     *
     * @throws Throwable what the service's snapshot() throws while a request is open
     */
    public function register(string $id, Sandboxable $service): void
    {
        if ($this->requestOpen) {
            $this->lateSnapshots[$id] ??= $service->snapshot();
        }

        $this->services[$id] = $service;
    }

    public function unregister(string $id): void
    {
        unset($this->services[$id]);
    }

    /**
     * Opens a request and captures the state of every registered service.
     *
     * @return array<string, SandboxSnapshot>
     */
    public function before(): array
    {
        $this->requestOpen = true;
        $this->lateSnapshots = [];
        $snapshots = [];

        foreach ($this->services as $id => $service) {
            $snapshots[$id] = $service->snapshot();
        }

        return $snapshots;
    }

    /**
     * Closes the request and restores every service captured by before()
     * or registered since. An identifier captured by before() gets that
     * snapshot, also when its service was replaced during the request.
     * Services unregistered during the request are skipped.
     *
     * @param array<string, SandboxSnapshot> $snapshots
     *
     * @throws SandboxException RT_9430 after attempting every restore
     */
    public function after(array $snapshots): void
    {
        // Adding even an empty array copies the caller's list.
        if ($this->lateSnapshots !== []) {
            $snapshots += $this->lateSnapshots;
            $this->lateSnapshots = [];
        }

        $this->requestOpen = false;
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
