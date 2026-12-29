# ADR-009: The Process-Level Net, Through the Contract's Error-Handling Port

## Status

Accepted — V4.1.0

## Date

2026-12-12

## Context

The request bracket (`RequestCycle`, ADR-005) catches what a request
throws, logs it through PSR-3 and answers a generic 500. Nothing else in
the runtime handles a failure: it installs no error or exception handler,
so a PHP warning in a request stays a warning and the request goes on, a
fatal error is left to PHP, and a failed request is logged without a
correlation ID that the caller could quote. kariricode/framework leaves
error responses and logging to this package and installs no handler
itself (its ADR-006 and ADR-013).

KaririCode Specification ADR-001, decision 6, gives every process a net
that takes what no edge caught and reports each failure once with a
correlation ID. kariricode/error-handling implements it. This package may
not require it: a component reaches another through kariricode/contract
and the PSR interfaces only (Specification §31, checked by
`ArfaConformanceTest`). kariricode/contract 2.15.0 adds the port of the
net, `ErrorHandling\ErrorHandler` with `install()` and `report()`
(its ADR-012).

## Decision

1. `Runtime::useErrorHandler(ErrorHandler $errorHandler): self` gives the
   worker a net, typed against the contract's port; the property
   `$errorHandler` shows which one, null until one is given. A later call
   replaces it before `run()`.
2. `run()` installs it before the driver serves. Installing is idempotent,
   so an application that installed the same handler earlier, at the top of
   its front controller, loses nothing.
3. The request bracket reports each failed request through the handler,
   once and under its correlation ID, in place of the PSR-3 error record:
   `WorkerLifecycle::requestFailed()` calls `report()` when a handler is
   set. The client still gets the generic 500, and the `RequestFailed`
   event is still emitted.
4. A malformed request (`requestRejected()`, a client fault) and a failing
   lifecycle hook stay PSR-3 records: neither is a failure of the request
   handler.
5. `RuntimeFactory` takes the handler from the container when it is bound
   under `KaririCode\Contract\ErrorHandling\ErrorHandler`; another type
   there fails with RT_9420, as for the other optional entries.
6. Without a handler nothing changes, so 4.1.0 is a minor release: PHP's
   own handlers stay in place and a failed request is logged through PSR-3
   as in 4.0.5.

## Consequences

### Positive

- With kariricode/error-handling, a PHP warning in a request becomes an
  `ErrorException` the bracket answers with the generic 500, a fatal error
  is reported and answered at shutdown, and each failure is reported once,
  through one reporter, under a correlation ID.
- Any implementation of the port plugs in, through the code or the
  container; the runtime still depends on PHP, kariricode/contract,
  kariricode/exception and PSR interfaces only.

### Negative

- The generic 500 does not carry the correlation ID: the answer stays the
  one of 4.0.5. The report, which the bracket makes before it answers,
  carries it.
- With a handler, a warning that an application used to ignore fails the
  request. That is the purpose of the net, and the reason it is opt-in in
  4.x.

## Alternatives Considered

- **Require kariricode/error-handling.** Rejected: Specification §31, and
  every worker would carry one implementation.
- **A net installed by default.** Rejected for 4.x: it turns warnings into
  failures for applications that did not ask for it; a later major release
  may revisit it.
- **Report through the handler and log through PSR-3 as well.** Rejected:
  one failure would be recorded twice, once without its correlation ID.
- **A fifth parameter of `Runtime::boot()`.** Rejected: Specification §13
  allows four parameters, and a method keeps `boot()` as it is.

## References

- kariricode/contract ADR-012 (the error-handling port) and SPEC-001 §8.9.
- KaririCode Specification ADR-001 (protocol-agnostic error model),
  decision 6; Specification §13 and §31.
- kariricode/error-handling ADR-001 (the process-level net) and ADR-002
  (report once, with a correlation ID).
- kariricode/framework ADR-006 (the HTTP kernel) and ADR-013 (bootstrappers
  withdrawn).
- ADR-004 (the framework integration boundary) and ADR-005 (worker loop
  ownership) of this package.
