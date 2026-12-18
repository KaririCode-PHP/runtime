# ADR-010: One Final Class per Failure

## Status

Accepted — 6.0.0 (amends ADR-008)

## Date

2026-12-18

## Context

KaririCode Specification 4.8.1 §8.4 (errata E-073 to E-076) settles the
shape of a failure: each failure a component raises is a final class on
the base of its family; its private constructor fixes the code; each
public static named constructor states one rule and takes no text from its
caller.

Runtime 5.0.0 kept three classes for eight codes (ADR-008).
`ConfigurationException` carried 9400 to 9403, 9410 and 9411, and four of
its named constructors took the rule as text: `driverUnavailable($driver,
$requirement)`, `invalidEnvironmentValue($name, $value, $expected)`,
`missingDependency($package, $purpose)`, `invalidWorkerSetting($setting,
$expected, $value)` and `invalidListenAddress($reason, $listen)`. The
rejected value of each was kept outside the message in one property,
`$subject`, of type `?string`, whatever its type. The message of
`ContainerEntryException` repeated the container entry unquoted.

## Decision

- **One final class per code.** `UnknownDriverException` (9400),
  `DriverUnavailableException` (9401), `InvalidEnvironmentValueException`
  (9402), `MissingDependencyException` (9403),
  `InvalidWorkerSettingException` (9410) and `InvalidListenAddressException`
  (9411), each with a private constructor that fixes its code;
  `ContainerEntryException` (9420) and `SandboxException` (9430) keep their
  names.
- **No text from callers.** Each rule is a named constructor:
  `DriverUnavailableException::frankenPhpWorker()`, `frankenPhpSapi()`,
  `roadRunnerHttp()`, `roadRunnerNotHttp()`, `swoole()` and `phpFpm()`;
  `InvalidEnvironmentValueException::notAnInteger()` and `notABoolean()`;
  `InvalidWorkerSettingException::belowOne()` and `negative()`;
  `InvalidListenAddressException::unterminatedIpv6()`, `textAfterIpv6()`,
  `missingHost()` and `portOutOfRange()`.
- **Typed data, not `$subject`.** What a failure rejected is a property of
  its own type: `$value` of an unknown driver or an environment variable,
  `$setting` and `$value` of a worker setting, `$listen` of an address,
  `$id` and `$type` of a container entry. It stays out of the message
  (E-047); the names of variables, settings and entries go through
  `quote()`.
- **The interface keeps the 5.x name.** `ConfigurationException` becomes the
  interface of 9400 to 9411, so a `catch` of it keeps working; every
  failure still implements the marker `RuntimeException`.

## Consequences

### Positive

- A handler reads the class and its typed data, or catches the interface as
  before; each rule has one wording, written once in its class.

### Negative

- A major release: the named constructors change, and code that read
  `$subject` reads the property of the class. The README's "Upgrading from
  5.x" maps every 5.x named constructor.

## Alternatives Considered

- **Keep `ConfigurationException` with its six codes.** Rejected: §8.4 gives
  each code its class, and four named constructors took their rule as text.
- **Keep `$subject`.** Rejected: one untyped property for an integer, an
  address and a name tells a handler less than a property of each type.

## References

- KaririCode Specification 4.8.1 §8.4; errata E-047, E-073 to E-076.
- ADR-001; ADR-008.
