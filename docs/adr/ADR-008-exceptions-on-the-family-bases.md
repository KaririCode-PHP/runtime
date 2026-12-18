# ADR-008: Exceptions on the kariricode/exception Family Bases, Block 9400–9499

## Status

Accepted — V4.0.5

## Date

2026-11-28

## Context

The 4.0.5 review threw one final `RuntimeException` (a subclass of SPL's)
with five factories, numbered RT-9100 to RT-9130, and messages that
started with `RT-<code>: ` and quoted the rejected values: the unknown
driver name, the malformed environment value, the `RR_MODE` of a
non-HTTP RoadRunner worker. The value objects threw SPL's
`InvalidArgumentException` with the rejected setting or address in the
message, and `RuntimeFactory` threw SPL's `UnexpectedValueException`.

KaririCode Specification V4.3.3 §8.4 asks every concrete exception to
extend the kariricode/exception base of exactly one kariricode/contract
family and to carry a case of the component's code table; errata E-047
keeps rejected values out of messages. The registry of record,
CODE-BLOCKS.md of kariricode/exception, gives 9100–9199 to kariricode/i18n,
which throws more codes there, and proposes 9400–9499 for this package,
with the codes moved by +300.

### Prior Art

- kariricode/i18n ADR-I18N-008 and kariricode/event-dispatcher: the same
  move, with a marker interface per package and the subject property for
  rejected values.

## Decision

1. `RtCode` is the code table: prefix `RT`, block 9400–9499, laid out by
   failure.

   | 4.0.5 | Now | Case | Exception (family) |
   |---|---|---|---|
   | RT-9100 | RT_9400 | `UnknownDriver` | `ConfigurationException` (Configuration) |
   | RT-9101 | RT_9401 | `DriverUnavailable` | `ConfigurationException` (Configuration) |
   | RT-9102 | RT_9402 | `InvalidEnvironmentValue` | `ConfigurationException` (Configuration) |
   | RT-9103 | RT_9403 | `MissingDependency` | `ConfigurationException` (Configuration) |
   | SPL `InvalidArgumentException` | RT_9410 | `InvalidWorkerSetting` | `ConfigurationException` (Configuration) |
   | SPL `InvalidArgumentException` | RT_9411 | `InvalidListenAddress` | `ConfigurationException` (Configuration) |
   | SPL `UnexpectedValueException` | RT_9420 | `UnexpectedContainerEntry` | `ContainerEntryException` (ContainerFailure) |
   | RT-9130 | RT_9430 | `SandboxRestoreFailed` | `SandboxException` (Runtime) |

2. `KaririCode\Runtime\Exception\RuntimeException` becomes the marker
   interface every exception of the package implements, with
   `$errorCode`, so a `catch` written against the 4.0.5 class still covers
   every failure the package raises.
3. Messages start with `[RT_<code>]` (the base's format) and quote
   identifiers through `quote()`; the rejected value — a driver name, an
   environment value, a worker setting, a listen address — is kept in
   `ConfigurationException::$subject`, never in the message. A restore
   failure names the services, keeps them in `$serviceIds` and the first
   cause as the previous exception, without copying its message.
4. `ConfigurationException` extends `InvalidArgumentException`, as the
   value-object errors did; the error-code range is declared in
   `extra.kariricode.error-code-range`.

## Consequences

### Positive

- One code table checked against the registry; one catch point; each
  failure maps to a contract family, so an HTTP edge or a supervisor can
  decide by family.
- Malformed configuration no longer reaches logs through exception
  messages.

### Negative

- Codes, classes and message formats change before the first release:
  `catch (\UnexpectedValueException)` around `RuntimeFactory` and code
  that parsed `RT-91xx: ` from messages must follow.
- The registry still lists the block as proposed; kariricode/exception's
  CODE-BLOCKS.md must record the claim (QD-V433 open items).

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Keep 9100–9199 | the block belongs to kariricode/i18n, which throws more codes in it |
| One class per code | six Configuration cases share one cause, a deployment the runtime cannot boot in; the code tells them apart |
| Keep SPL exceptions in the value objects | they would be the only failures without a code or a family, and they echoed the rejected values |

## References

- KaririCode Specification V4.3.3 §8.4; errata E-047.
- kariricode/exception 2.0: CODE-BLOCKS.md, `ConfigurationException`, `ContainerException`, `RuntimeException`.
- kariricode/i18n ADR-I18N-008.

## Amendment — 6.0.0 (2026-12-18)

ADR-010 gives each code its own final class: `ConfigurationException`
becomes the interface of 9400 to 9411, and the rejected value moves from
`$subject` to a typed property of each class. The block, its codes and the
families stay as this record decided.
