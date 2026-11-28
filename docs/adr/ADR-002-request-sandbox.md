# ADR-002 — RequestSandbox: Snapshot/Restore over Reset-to-Default

**Status:** Accepted (revised in 4.0.5) · **Component:** kariricode/runtime · **ARFA:** 1.3 (P1) · **Spec:** V4.0

## Context

In a persistent worker, services survive across requests. State mutated by request N (current tenant, identity, locale) leaks into request N+1 unless it is reset. Some state must survive on purpose: connection pools, configuration, warmed caches.

## Decision

1. Services with request-scoped state implement `Contract\Sandboxable` (`snapshot()`, `restore()`); `RequestSandbox` captures every registered service before a request and restores it after.
2. **Restore-all-then-throw:** `after()` attempts every restore even when one fails, then raises RT-9130 naming every failed service. The exception ends the worker; a partially restored process must not serve again.
3. **One instance per worker:** the sandbox used by the runtime is the one the application registers services in. `RuntimeFactory` and `RuntimeServiceProvider` pass the container's instance to `Runtime::boot()` (ADR-004).
4. **Sequential precondition:** snapshots are process-global, so requests in one process must run strictly one after another. The Swoole driver disables `enable_coroutine` (ADR-006).
5. Garbage collection is not the sandbox's concern: persistent drivers call `gc_collect_cycles()` after each response is sent (ADR-005).

## Alternatives Considered

- **Reset-to-default** (re-instantiate services per request) — rejected: destroys legitimate worker-lifetime state and pays construction costs per request.
- **Container clone per request** (Octane-style application sandbox) — rejected for this component: it requires owning the container; the snapshot contract works with any container.
- **Fail-fast on first restore error** (4.0.4) — rejected: leaves later services dirty and skipped the `RequestEnd` event.

## Consequences

**Positive**
- Each service defines precisely what "request state" means.
- No leak survives a failing restore: every service is restored, and the worker ends.

**Negative**
- Services must implement `Sandboxable`; forgetting to register one leaks its state.
- Coroutine concurrency inside one process is not supported by this model.

## References

- PHP-FIG PSR-11 — https://www.php-fig.org/psr/psr-11/
- FrankenPHP worker docs, "State persistence" — https://github.com/php/frankenphp/blob/main/docs/worker.md
- ADR-004, ADR-005, ADR-006
