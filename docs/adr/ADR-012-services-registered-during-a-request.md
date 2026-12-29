# ADR-012: Services Registered During a Request Are Isolated Too

## Status

Accepted — 6.3.0

## Date

2026-12-28

## Context

ADR-002 captures every registered service before a request and restores it
after. A container that builds services on first use registers some of them
only during a request. Until 6.2.0, `after()` left such a service untouched
and the next `before()` captured what that request had left as the clean
state: the tenant of one request was the starting tenant of every later one,
until the worker recycled. The documentation asked applications to register
every service before `run()`, but nothing reported a late registration.

### Prior Art

- The kariricode/runtime sandbox itself since 4.0.5 (ADR-002): snapshot,
  restore all, then fail.
- A container cloned for each request, the application sandbox of Laravel
  Octane, drops with the clone what the request built. ADR-002 rejected that
  model, because it needs to own the container.

## Decision

1. A request is open from `before()` to `after()`. While it is open,
   `register()` takes the service's snapshot at once, and `after()` restores
   it with those of `before()`. The signatures do not change.
2. The first snapshot of an identifier in a request is the one restored. One
   that `before()` took stays when the service is replaced during the request,
   and registering a late service again does not capture it a second time: by
   then it may hold request state.
3. When `snapshot()` fails in `register()`, the failure propagates and the
   service is not registered. A service that cannot be captured cannot be
   restored. Until 6.2.0 `register()` threw nothing, so within 6.x this is an
   exception to the compatibility promise (KaririCode Specification 4.11.0
   §32.3). It is made on purpose, for security: otherwise the state of one
   request would reach the next, and nothing would show it.
4. `after()` closes the request and drops the snapshots, also when a restore
   fails. `before()` drops those of a request that never reached `after()`.
5. The state at registration is taken as clean. The sandbox cannot know what a
   service held before it.

## Consequences

### Positive

- A service the container builds during a request no longer carries one
  tenant, user or locale into the next request.
- A late service whose `restore()` fails ends the worker with RT_9430, as any
  other.

### Negative

- A service registered after it received request state keeps that state, which
  is restored after every request: register it when it is built, before it is
  used.
- `register()` can call `snapshot()`, so a service that registers itself in its
  constructor must do it after its properties are initialised.

## Alternatives Considered

- **Refuse `register()` during a request.** Rejected: containers that build on
  first use depend on it, so every one of them would fail within 6.x.
- **Unregister late services after the request.** Rejected: the container keeps
  the instance and does not register it again, so its state would leak with
  nothing to show it.
- **Document the limit only.** Rejected: the failure is silent and crosses
  tenants.

## References

- ADR-002; ADR-004; ADR-006; SPEC-001 §5.
- KaririCode Specification 4.11.0 §32.3 (the compatibility promise).
