# ADR-013 — Quote the incident ID on a generic 500

## Status

Proposed. Amends the generic response consequence of ADR-009.

## Date

2026-12-28

## Context

The request bracket reports before it responds. It used to discard the
returned Incident. A caller seeing only the generic JSON body could not
identify the record when the handler generated its own ID.

## Decision

WorkerLifecycle::reportRequestFailure returns the ID from the existing
Contract port and emits RequestFailed once. RequestCycle::runWithCorrelation
passes that value on the current call stack. Preserve requestFailed and
run for consumers with a void method or a zero-argument callback.

The four built-in drivers use HttpMessageFactory to add X-Correlation-ID
to a generic 500 only for an ID matching the Contract grammar. Never echo
request input directly. Keep the body, the response commitment checks and
the no-handler logging path. Do not add a dependency on ErrorHandling.

## Consequences

The caller can quote a generated ID. A missing or broken reporter can
leave the response without a reference. A request ID is a lookup aid,
never proof of identity or permission. No state is kept on a worker.
Custom drivers using run keep their existing callback contract and can
adopt runWithCorrelation separately.

## Alternatives Considered

- Changing the JSON body would break clients checking its exact shape.
- Storing the last incident on the lifecycle risks quoting a previous failure.
- Issuing a second report requires unnecessary work and cannot guarantee
  deduplication with an arbitrary implementation.

## References

- [ADR-009](ADR-009-the-error-handler.md)
- [Runtime specification](../spec/SPEC-001-runtime-v4.md)
- [Contract Incident](https://github.com/KaririCode-PHP/contract/blob/6b29e4867a790b0f839bce9e68ac81180f7e7f8a/src/ErrorHandling/Incident.php)
