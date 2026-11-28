# ADR-006 — Swoole in Sequential Mode (`enable_coroutine = false`)

**Status:** Accepted (new in 4.0.5) · **Component:** kariricode/runtime · **ARFA:** 1.3 · **Spec:** V4.0

## Context

With `enable_coroutine` enabled — Swoole's default — every `onRequest` callback runs in its own coroutine. When one request yields on I/O, another request starts **in the same process**. `RequestSandbox` snapshots are process-global (ADR-002): request B would snapshot A's dirty state, and A's restore would overwrite B's state mid-flight. 4.0.4 ran with coroutines enabled.

## Decision

1. The Swoole server runs with `enable_coroutine => false`: each worker process handles one request at a time. Concurrency comes from `worker_num` processes, the model FrankenPHP and RoadRunner use.
2. Per-process state is initialised on `workerStart` (after fork): `Started` is emitted by each worker, not the master, and metrics start at the worker's birth.
3. Multi-value headers are passed to `Response::header()` as one array; repeated calls with the same key overwrite, which dropped all but the last `Set-Cookie`.
4. Requests are converted with `HttpMessageFactory::fromSwoole()`: `$_SERVER`-shaped server params (`REMOTE_ADDR`, `HTTP_*`), protocol version, and nyholm's `normalizeFiles()` for uploads.
5. IPv6 listen addresses open an IPv6 socket (`SWOOLE_SOCK_TCP6`) with the bare host.

## Alternatives Considered

- **Coroutine-local state** (`Coroutine::getContext()`, Hyperf-style) — rejected for now: it requires every stateful service to be coroutine-aware; the snapshot contract cannot provide that isolation.
- **Keep coroutines and document the risk** — rejected: silent cross-request state corruption.

## Consequences

**Positive**
- Sandbox guarantees hold under Swoole exactly as under FrankenPHP and RoadRunner.
- Blocking I/O in handlers is safe (it blocks one worker, not other requests' state).

**Negative**
- No in-process concurrency: throughput scales with `worker_num`.

## References

- Swoole `enable_coroutine` RFC — https://github.com/swoole/swoole-wiki/blob/master/doc/2.3.51%20-%20enable_coroutine.md
- quioteframework/worker-swoole (same trade-off) — https://github.com/quioteframework/worker-swoole
- OpenSwoole `Response::header()` — https://openswoole.com/docs/modules/swoole-http-response-header
- utopia-php/http PR #258 (multi-value headers) — https://github.com/utopia-php/http/pull/258
- OpenSwoole v22 changelog (`\Swoole` still supported) — https://github.com/openswoole/ext-openswoole/releases
