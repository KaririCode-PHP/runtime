# ADR-004: Framework Integration Boundary

## Status

Accepted — V4.0.5 (new in 4.0.5; decision 3 revised 2026-11-28); ARFA 1.3

## Date

2026-09-29; decision 3 revised 2026-11-28

## Context

The KaririCode framework depends on the runtime, not the reverse, and `kariricode/framework` is not published on Packagist: requiring it (even in `require-dev`) made `composer install` fail. Yet the framework needs a provider, and applications must register `Sandboxable` services in the same `RequestSandbox` the runtime restores. In 4.0.4 the provider bound one sandbox while `Runtime::boot()` created another, so registered services were never restored.

## Decision

1. `Provider\RuntimeFactory` is the typed integration point: `__invoke(Psr\Container\ContainerInterface): Runtime`. It takes `WorkerConfig`, `LoggerInterface` and `RequestSandbox` from the container when present, and passes the container's sandbox to `Runtime::boot()`.
2. `Provider\RuntimeServiceProvider` keeps the framework-facing API and delegates to the factory. Its `bindings()` map is typed and unit-tested.
3. `RuntimeServiceProvider` implements `KaririCode\Contract\DI\ServiceProvider` and registers into a `KaririCode\Contract\DI\BindableContainer` (kariricode/contract 2.11). Implementations of that port also implement PSR-11 and pass themselves to factories, as kariricode/dependency-injection does, so the bindings receive a PSR-11 container. The runtime and the framework both depend on the contract and neither on the other; the provider needs no analysis suppression.

## Consequences

### Positive

- Any PSR-11 container can boot the runtime with full type safety.
- Services registered through the container are the ones restored after each request.

### Negative

- `register()` accepts only a `BindableContainer`; a container of another framework uses `RuntimeFactory`, or an adapter that implements the port.
- The runtime gains one runtime dependency, kariricode/contract, which holds interfaces only.

## Alternatives Considered

- **Require the framework or DI package** — rejected: circular dependency and an unresolvable install.
- **Define a local container interface** — rejected: the framework's container would have to implement a runtime-owned interface, inverting the dependency.
- **Receive the container as `object`** (4.0.5 as delivered) — superseded: one untyped call behind `@phpstan-ignore method.notFound`, resting on an assumed `bind(string, Closure, bool)` signature of a container that was not published. The shared port in kariricode/contract removes both.
- **Remove the provider** — rejected: existing framework configuration references it.

## References

- PHP-FIG PSR-11 — https://www.php-fig.org/psr/psr-11/
- kariricode/contract 2.11: `DI\ServiceProvider`, `DI\BindableContainer`
- ARFA 1.3 ecosystem rule: zero circular dependencies
- ADR-002
