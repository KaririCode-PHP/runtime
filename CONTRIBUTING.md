# Contributing to KaririCode Runtime

Part of the KaririCode Framework. Contributions follow **ARFA 1.3 (Level 1)**
and the **KaririCode Specification 4.11.0**. A pull request is mergeable only
when `composer check` passes.

## Requirements

- PHP 8.4+ and Composer 2
- [KaririCode Devkit](https://github.com/KaririCode-PHP/devkit) (`kcode`):
  install once the release that `.github/workflows/ci.yml` pins by version and
  SHA-256; pcov or Xdebug for mutation testing; Valgrind for the instruction lane
- None of the server runtimes: FrankenPHP, RoadRunner and Swoole are
  simulated in the unit tests, and the integration suite drives PHP's
  built-in server

```bash
git clone https://github.com/KaririCode-PHP/runtime.git
cd runtime
composer install     # the runtime and the driver packages, from composer.lock
kcode init           # the toolchain pinned in devkit.php, into .kcode/ (ADR-007)
composer check       # cs-check, phpstan, psalm, complexity, the three suites, mutation
composer security    # validate, audit of both locks, secret scan, fail-closed tests
```

## Quality Gates

| Gate | Command | Must report |
|---|---|---|
| Tests | `composer test` (`kcode test --testsuite=unit` for one suite) | OK, no warnings, notices, risky tests or deprecations |
| Conformance | `composer test-conformance` | OK |
| PHPStan, level max, strict and PHPUnit rules, cognitive complexity ≤ 15, `src` and `tests` | `composer phpstan` | `[OK] No errors` |
| Psalm, error level 1 | `composer psalm` | `No errors found!` |
| PER Coding Style | `composer cs-check` (`composer cs-fix` to apply) | 0 files to fix |
| Complexity (§13) | `composer complexity` | cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4; `tools/complexity-baseline.json` may only shrink |
| Mutation testing | `composer mutation` | MSI ≥ 80 and covered MSI ≥ 80 |
| Security | `composer security` | valid manifest and lock, no advisories in either lock, no secrets, and the `fail-closed` tests pass (`kcode test --group=fail-closed`) |
| SBOM | `composer sbom` | CycloneDX 1.5 written to `sbom.cdx.json` |
| Instruction lane (§13.4) | `composer perf-cachegrind` | `runtime-request` within 1% of `tools/quality/devkit-instructions.json`, in the `opcache` and `jit` modes (ADR-011) |

A surviving mutant is either killed with a test or documented as equivalent
in the quality record of the version ([docs/quality](docs/quality)).

## Code Standards

1. `declare(strict_types=1)` in every file; one class, interface or enum per
   file.
2. Concrete classes are `final`; value objects and configuration are
   `final readonly`.
3. No `toArray()`/`fromArray()`/`jsonSerialize()`, no getters without logic
   (public readonly properties or property hooks instead), no
   Manager/Helper/Util names.
4. No global or static mutable state: a worker serves many requests, and
   whatever survives one request must be registered in the
   `RequestSandbox` (ADR-002).
5. Drivers are injected; the runtime keeps no registry of them (ADR-001).
6. A driver change comes with a test through its simulator, and with an
   integration test when PHP's built-in server can show the behaviour.
7. Each code of `RtCode` has its own final class, with a private constructor
   and one named constructor per rule, which takes no text from its caller;
   a rejected value stays out of the message, in a typed property
   (Specification 4.11.0 §8.4, E-047; ADR-010). `ExceptionShapeTest` checks
   the shape.

### Documentation

- Each source file opens with a 72-column section marker naming its role.
- No tautological docs ("Gets the…", "Executes the…", "Represents a…") and
  no `{@inheritDoc}`.

### Testing

- Every behaviour change comes with a test; every bug fix with a regression
  test that fails on the previous code.
- Unit tests isolate one class; integration tests run the front controller
  under PHP's built-in server; the conformance suite checks the ARFA 1.3 and
  Spec rules a tool can check.

## Architecture Decisions

Read `docs/adr/` before structural changes. New decisions get an ADR named
`ADR-NNN-title.md` with the sections Status, Date, Context (with Prior
Art), Decision, Consequences (Positive, Negative), Alternatives Considered
and References.

## Pull Request Process

1. Branch from `main`.
2. Write the failing test first.
3. Implement, then run `composer check`.
4. Add an entry under `[Unreleased]` in `CHANGELOG.md`.
5. Reference the ADRs and SPEC sections your change touches.
