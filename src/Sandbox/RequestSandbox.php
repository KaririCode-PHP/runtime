<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Sandbox;

use KaririCode\Runtime\Contract\Sandboxable;
use KaririCode\Runtime\Exception\RuntimeException;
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
// RT-9130 naming all failures: a partially restored worker must not
// serve another request, and the exception ends it.
// ─────────────────────────────────────────────────────────────────────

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
     * @throws RuntimeException RT-9130 after attempting every restore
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
            throw RuntimeException::sandboxRestoreFailed($failedIds, $firstFailure);
        }
    }
}
