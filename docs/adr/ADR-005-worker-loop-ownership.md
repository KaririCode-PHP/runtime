# ADR-005 — Worker Loop Ownership and Process Termination

**Status:** Accepted (new in 4.0.5) · **Component:** kariricode/runtime · **ARFA:** 1.3 · **Spec:** V4.0

## Context

In 4.0.4 the FrankenPHP driver decided to recycle **inside** the request callback by returning `false`. `frankenphp_handle_request()` discards the callback's return value; it returns false only when the server stops the worker. `maxRequests` and `memoryLimitMb` therefore never recycled a FrankenPHP worker. The RoadRunner driver broke out of its loop and exited without telling RoadRunner, and drivers exited the process themselves, which made their loops untestable.

## Decision

1. **The decision lives in the loop, never in the transport callback**, as in FrankenPHP's documented worker script, Symfony 7.4's `FrankenPhpWorkerRunner` and php-runtime:

   ```php
   ignore_user_abort(true);
   while (frankenphp_handle_request($callback)) {
       gc_collect_cycles();                 // after the response is sent
       if ($config->recycleReason(...)) {   // pure decision (ADR-003)
           break;
       }
   }
   ```

2. `ignore_user_abort(true)` is set in FrankenPHP worker mode: without it, aborted requests can wedge workers.
3. RoadRunner recycles with the documented handshake: `WorkerInterface::stop()` and **continue** — RoadRunner answers with a stop command, the next `waitRequest()` returns null and the loop ends. A malformed payload is answered with 400; a handler failure with a generic 500 through `respond()`.
4. `RuntimeDriver::serve()` returns `void` when the worker must stop; `Runtime::run(): never` exits. Existing implementations declared `never` remain compatible (`never` is a subtype of `void`).
5. `WorkerEvent::Stopping` is emitted on every exit path (recycle and server shutdown).

## Alternatives Considered

- **Keep the callback-return protocol** — rejected: the SAPI ignores it.
- **Drivers call `exit()`** — rejected: untestable loops; process termination is a composition-root concern.
- **Exit on RoadRunner recycle without `stop()`** — rejected: the worker interface requires the handshake for a proper stop.

## Consequences

**Positive**
- Recycling works on every persistent driver and is covered by tests (FrankenPHP through a polyfill that discards callback returns, RoadRunner through a scripted worker).
- Garbage collection happens off the client's critical path.

**Negative**
- Custom drivers must return from `serve()` instead of exiting (still compatible when declared `never`).

## References

- FrankenPHP worker docs — https://github.com/php/frankenphp/blob/main/docs/worker.md
- FrankenPHP issue #2186 (ignore_user_abort) — https://github.com/php/frankenphp/issues/2186
- Symfony Runtime 7.4 FrankenPhpWorkerRunner — https://github.com/mttsch/symfony/commit/b81d09db36c9607e222f0f65e26677cac634f15f
- php-runtime FrankenPHP runner — https://github.com/php-runtime/runtime/pull/178/files
- RoadRunner quick start — https://github.com/roadrunner-server/docs/blob/master/intro/quick-start.md
- spiral/roadrunner-worker `WorkerInterface::stop()` docblock ("you MUST use continue")
