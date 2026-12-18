# ADR-011: An Instruction Lane for the Work of Each Request

## Status

Accepted — 6.0.0

## Date

2026-12-18

## Context

KaririCode Specification 4.8.1 §13.4 (E-078) keeps the speed of a component
on the request path with instruction lanes that Valgrind counts, in the
`opcache` and `jit` modes, against a committed baseline. In a long-running
worker every request passes through the runtime: the native request
becomes a PSR-7 request, the lifecycle hooks hear its start and its end,
the sandbox snapshots and restores the services that hold state, and the
driver writes the response. A wall-clock timing of a worker would measure
the server and the network, not this work.

## Decision

- One lane, `runtime-request` (`tools/quality/lane-request.php`), declared in
  `devkit.php` under `performance.benchmarks` and run by `composer
  perf-cachegrind` (`kcode perf:cachegrind`), with a tolerance of 1%. A pass
  serves 100 requests the way the Swoole driver serves them: the arrays of a
  native request through `HttpMessageFactory::fromSwoole()`, a
  `RequestCycle` with four sandboxed services and two lifecycle hooks, a JSON
  response of kariricode/http, and its status, headers and body read back as
  the driver writes them.
- The lane checks its totals (requests handled, none failed, the events the
  hooks heard, the bytes written) and fails when they differ.
- CI does not run Valgrind: the quality record states the counts of a local
  run on the PHP build of the baseline, and `composer perf-cachegrind`
  repeats them.

## Consequences

### Positive

- A change that slows the work of each request by more than 1% fails the
  lane before it ships.

### Negative

- The baseline is tied to one PHP build and to the version of kariricode/http
  in the lock; a new build or a new release of it means a new baseline,
  recorded with the reason in the same commit.

## Alternatives Considered

- **A lane per driver.** Rejected: FrankenPHP, RoadRunner and Swoole need
  their servers; the work the runtime adds is the same cycle under each.
- **Time a worker under load.** Rejected: §13.4 keeps times as the evidence
  of a claim, never as a gate.

## References

- KaririCode Specification 4.8.1 §13.4; erratum E-078.
- ADR-002; ADR-005; ADR-006.
