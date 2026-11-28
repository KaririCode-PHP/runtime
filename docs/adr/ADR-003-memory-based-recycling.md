# ADR-003 — Worker Recycling by Request Count and Memory

**Status:** Accepted (revised in 4.0.5) · **Component:** kariricode/runtime · **ARFA:** 1.3 · **Spec:** V4.0

## Context

Long-running PHP workers accumulate memory through leaks in application or library code. Recycling after a fixed request count bounds the damage but ignores actual memory: light requests recycle too early, heavy ones may reach PHP's `memory_limit` fatal first.

Servers solve part of this themselves: RoadRunner's supervisor offers `max_worker_memory` and `max_jobs` with graceful stops; Swoole offers `max_request`; FrankenPHP's documented worker script counts requests in the PHP loop. Laravel Octane's configuration registers `StopWorkerIfNecessary` on `WorkerErrorOccurred` and handles memory with a separate `garbage` collection threshold — earlier revisions of this ADR misattributed a per-request memory check to it.

In 4.0.4 the default threshold was 128 MB, equal to PHP's default `memory_limit`: under the default ini the recycle could never fire before the fatal error.

## Decision

1. `WorkerConfig::recycleReason(requestsServed, memoryBytes)` is a pure decision returning `RecycleReason::MemoryLimit`, `RecycleReason::MaxRequests` or null. Memory wins because it signals a leak.
2. It is evaluated **after** the response is sent, in the driver loop (ADR-005), using `memory_get_usage(true)` — the real allocation that matters for OOM.
3. Every served request counts, successful or failed.
4. Defaults: constructor `memoryLimitMb = 0` (explicit construction is an explicit choice); `WorkerConfig::fromEnvironment()` defaults to **80% of `memory_limit`** (0 when unlimited), so the threshold is reachable under any ini.
5. Applicability: FrankenPHP and RoadRunner apply both limits in the PHP loop (RoadRunner through the stop handshake); Swoole applies `maxRequests` through native `max_request` and ignores `memoryLimitMb`; PHP-FPM delegates to `pm.max_requests`.
6. A memory recycle emits `WorkerEvent::MemoryLimitExceeded` and logs the reason (info).

## Alternatives Considered

- **Request count only** — rejected: blind to heavy requests.
- **Fixed MB default** — rejected: unreachable or wasteful depending on the ini.
- **Check before handling the next request** — rejected: the decision after the response adds no client latency and avoids accepting a request the worker will not finish comfortably.

## Consequences

**Positive**
- The worker recycles below PHP's own limit by default.
- Hooks can distinguish memory pressure from routine recycling.

**Negative**
- `memory_get_usage(true)` reflects PHP's allocator, not the process RSS; server-side memory supervision (RoadRunner) remains complementary.

## References

- FrankenPHP worker docs, restart after N requests — https://github.com/php/frankenphp/blob/main/docs/worker.md
- RoadRunner features (max_memory graceful stop, max jobs) — https://github.com/spiral/roadrunner-binary
- Laravel Octane listener configuration (issue #260 dump) — https://github.com/laravel/octane/issues/260
- PHP `ini_parse_quantity()` — https://www.php.net/manual/en/function.ini-parse-quantity.php
