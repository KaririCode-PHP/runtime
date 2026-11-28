# ADR-004 — Framework Integration Boundary

**Status:** Accepted (new in 4.0.5) · **Component:** kariricode/runtime · **ARFA:** 1.3 · **Spec:** V4.0

## Context

The KaririCode framework depends on the runtime, not the reverse, and `kariricode/framework` is not published on Packagist: requiring it (even in `require-dev`) made `composer install` fail. Yet the framework needs a provider, and applications must register `Sandboxable` services in the same `RequestSandbox` the runtime restores. In 4.0.4 the provider bound one sandbox while `Runtime::boot()` created another, so registered services were never restored.

## Decision

1. `Provider\RuntimeFactory` is the typed integration point: `__invoke(Psr\Container\ContainerInterface): Runtime`. It takes `WorkerConfig`, `LoggerInterface` and `RequestSandbox` from the container when present, and passes the container's sandbox to `Runtime::boot()`.
2. `Provider\RuntimeServiceProvider` keeps the framework-facing API and delegates to the factory. Its `bindings()` map is typed and unit-tested.
3. The framework container is received as `object`. Its only structural requirement is `bind(string $id, Closure $factory, bool $singleton)` and passing a PSR-11 container to factories. That call is the package's single analysis suppression (`@phpstan-ignore method.notFound`), justified here.

## Alternatives Considered

- **Require the framework or DI package** — rejected: circular dependency and an unresolvable install.
- **Define a local container interface** — rejected: the framework's container would have to implement a runtime-owned interface, inverting the dependency.
- **Remove the provider** — rejected: existing framework configuration references it.

## Consequences

**Positive**
- Any PSR-11 container can boot the runtime with full type safety.
- Services registered through the container are the ones restored after each request.

**Negative**
- The `bind(…, singleton: true)` signature is an assumption about the unpublished V4 container; verify it when that package is published.

## References

- PHP-FIG PSR-11 — https://www.php-fig.org/psr/psr-11/
- ARFA 1.3 ecosystem rule: zero circular dependencies
- ADR-002
