# ADR-001 — Driver Abstraction and Detection

**Status:** Accepted (revised in 4.0.5) · **Component:** kariricode/runtime · **ARFA:** 1.3 · **Spec:** V4.0

## Context

One PSR-15 application must run unchanged under four execution models: FrankenPHP worker mode, RoadRunner, Swoole, and classic request-per-execution SAPIs (PHP-FPM, CGI, mod_php, FrankenPHP classic mode). They differ in how a request arrives, how a response leaves, and who owns the process loop.

Auto-detection must not guess. Two 4.0.4 heuristics were unsound:

- `function_exists('frankenphp_handle_request')` is also true in FrankenPHP **classic** mode, where calling the function throws.
- `extension_loaded('swoole')` is true in PHP-FPM images that ship the extension; selecting Swoole there starts a server inside an FPM request.

A silent fallback to the PHP-FPM driver was also unsafe: inside FrankenPHP or RoadRunner, request-per-process semantics speak the wrong protocol to the server.

## Decision

1. A `RuntimeDriver` adapts transport only. The request bracket lives in `Lifecycle\RequestCycle`; process termination lives in `Runtime::run()` (ADR-005).
2. Detection trusts only markers the process manager sets:

   | Driver | Marker |
   |---|---|
   | FrankenPHP | `frankenphp_handle_request()` **and** `FRANKENPHP_WORKER` (the check Symfony Runtime 7.4 uses) |
   | RoadRunner | `RR_MODE === 'http'`; any other `RR_MODE` (jobs, grpc, temporal…) raises RT-9101 |
   | PHP-FPM | everything else |
   | Swoole | never detected — explicit `KARIRICODE_RUNTIME_DRIVER=swoole` only |

3. `isAvailable()` is checked **before** instantiation and covers every requirement, including PHP packages (nyholm/psr7, spiral/roadrunner-http).
4. No fallback: an unavailable driver, detected or explicit, raises RT-9101 at boot.
5. Custom drivers are injected with `Runtime::boot(driverFactory: …)`; there is no process-global registry.

## Alternatives Considered

- **Detect by function/extension presence** — rejected: both signals exist where the runtime must not be used (see Context).
- **Silent fallback to PHP-FPM** — rejected: hides misconfiguration and corrupts the RoadRunner/FrankenPHP protocols.
- **Static driver registry** (4.0.2–4.0.4) — rejected: global mutable state leaked between tests and required a reset hook; injection needs neither.

## Consequences

**Positive**
- A misconfigured worker fails at boot with a coded, actionable message.
- FrankenPHP classic mode is served correctly by the PHP-FPM driver.
- Drivers are small and uniform; accounting cannot diverge between runtimes.

**Negative**
- Swoole deployments must set `KARIRICODE_RUNTIME_DRIVER=swoole`.
- Deployments that relied on the silent fallback now fail loudly (intended).

## References

- FrankenPHP worker mode — https://github.com/php/frankenphp/blob/main/docs/worker.md
- Symfony Runtime 7.4, FrankenPHP worker detection — https://github.com/mttsch/symfony/commit/b81d09db36c9607e222f0f65e26677cac634f15f
- RoadRunner PHP worker environment (`RR_MODE`) — https://docs.roadrunner.dev/docs/php-worker/environment
- ADR-005 (loop ownership), ADR-006 (Swoole sequential mode)
