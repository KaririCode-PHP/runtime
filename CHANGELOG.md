# Changelog

All notable changes to `kariricode/runtime`. Format: Breaking / Added / Changed / Fixed. Errata IDs refer to [SPEC-001 §16](docs/spec/SPEC-001-runtime-v4.md).

## [Unreleased]

### Tests

- The development requirement on `kariricode/http` accepts 7.0 beside 6.x. The drivers use its
  factories and messages, which 7.0 keeps.

## [6.4.0] — 2027-01-02

### Fixed

- **A response that Swoole refuses to send is a failure.** When `Response::end()`
  refuses the content, because it is larger than `output_buffer_size` in process mode,
  the client gets the status and the headers without a body. The request counted as
  handled and nothing was reported. Now it counts as failed, and the new
  `ResponseNotSentException` (RT_9440) reaches the logger or the error handler. A client
  that left is no failure, as before. The modes that the driver starts on Swoole 6 and
  OpenSwoole 25 have no such limit by default.
- A generic 500 that Swoole cannot send either no longer ends the worker.

### Documentation

- SPEC-001 calls ARFA level 1 by its name in the standard, Core.

## [6.3.0] — 2026-12-28

### Security

- A `Sandboxable` registered during a request, such as a service the container
  builds on first use, is now restored after it. Before, it kept what that
  request left (its tenant, for example) for every later request of the worker
  (ADR-012). To do so, `register()` calls the service's `snapshot()` while a
  request is open, and a failure of `snapshot()` reaches the caller of
  `register()`: a service that registers itself in its constructor must do it
  after its properties are set. This new failure is an exception to the
  compatibility promise of the README, made for security.

### Fixed

- When the body stream of a response fails while it is sent, under PHP-FPM or
  FrankenPHP, the JSON 500 no longer carries the headers of that response (its
  cookies, `Cache-Control`, `Content-Length` or `Content-Encoding`) nor the part
  of its body that PHP still held. Headers of other names, which your front
  controller sets itself with `header()`, stay on the 500. Once output has left
  PHP, the response is cut, as before: read what can fail before you return the
  response. With `zlib.output_compression` on, PHP keeps what it has compressed:
  the 500 of a body that fails after 16 KiB still stands after that part.
- Under Swoole, the JSON 500 for a response whose body stream fails no longer
  carries the headers of that response: the driver reads the body before it sets
  the status and the headers.
- A PSR-3 logger or an error handler that throws, for example because the disk is
  full, no longer ends the worker before the JSON 500 is sent. The request is
  answered, the worker goes on and the record is lost: PHP's error log names the
  first such failure of the worker (under PHP-FPM, of the request) by class, file
  and line. Watch that log.
- A handler that leaves an output buffer open which PHP does not let go, such as
  `ob_gzhandler` after `ob_flush()`, no longer keeps a PHP-FPM or FrankenPHP
  worker busy for ever: the request is answered, and what that buffer holds is
  the beginning of the body. Close such a buffer in the code that opens it.

### Changed

- **`kariricode/exception` ^3.0 is required.** 2.x is no longer accepted, because its support ends.
  Exception 3.0 changes no class, family, code or message of the exceptions of this package. Only code that
  uses `InvalidCodeBlockException`, `InvalidErrorCodeTableException` or `InvalidFailureException` of
  `kariricode/exception` may have to change: 3.0 replaces the last two by six classes, and every one is
  built by a named constructor. See its
  [upgrade guide](https://github.com/KaririCode-PHP/exception/blob/main/UPGRADE.md#upgrading-from-2x-to-30).
  The other KaririCode packages of the application have to accept 3.0 too, as `kariricode/http` does from
  6.3.0 on and `kariricode/error-handling` from 2.3.0 on. This package does not require them, so name them
  in the update: `composer update "kariricode/*"`.
- For the development of this package only: the tests that check a refusal form the group `fail-closed`, which
  `composer security` runs, and the cognitive complexity of a method is at most 15 by the rule of DevKit
  (Specification 4.10.1, E-099).
- The package declares KaririCode Specification 4.11.0 (`extra.kariricode.spec`), and its quality
  record is [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md). CI runs the gates with
  KaririCode DevKit 1.15.0, pinned by version and SHA-256.

### Documentation

- SECURITY.md and the README say what to configure in a proxy in front of
  PHP-FPM or Swoole: it must drop header names with an underscore, because
  `X_Forwarded_For` is read as `X-Forwarded-For` there.
- The README opens with what the library is for, its use cases and its feature
  families (Specification 4.11.0 §17.2, E-101).

## [6.2.0] — 2026-12-22

### Added

- `Environment` and `RuntimeServiceProvider` take an `EnvironmentResolver` of
  kariricode/contract, so the runtime reads its variables from the source the
  application configures its other packages with. Without one, both read the
  process environment as before.

## [6.1.1] — 2026-12-19

### Changed

- SECURITY.md says how to report a vulnerability and which versions are
  supported. The code is that of 6.1.0.

## [6.1.0] - 2026-12-18

### Added

- `RuntimeServiceProvider` is declared under `extra.kariricode.providers` of composer.json,
  so kariricode/framework 6.1 boots it when the package is installed
  (framework ADR-021); an application that builds it with its own
  configuration passes that instance, which takes the place of the
  declared class.

## [6.0.0] — 2026-12-18

Conformance with KaririCode Specification 4.8.1: each failure has its own
final class, and an instruction lane keeps the work of each request. The
drivers, the request cycle and the sandbox behave as before.

### Changed

- **Breaking:** one final class per code (§8.4, E-073, E-074; ADR-010):
  `UnknownDriverException`, `DriverUnavailableException`,
  `InvalidEnvironmentValueException`, `MissingDependencyException`,
  `InvalidWorkerSettingException` and `InvalidListenAddressException` take
  the six codes `ConfigurationException` carried, built by named
  constructors that take no text from their callers.
  `ConfigurationException` becomes the interface of 9400–9411, so a `catch`
  of it keeps working. The README's "Upgrading from 5.x" maps every 5.x
  named constructor.
- **Breaking:** `$subject` is gone; a rejected value is a typed property of
  its class (`$value`, `$setting`, `$listen`, `$name`), outside the message
  (E-047).
- `ContainerEntryException` quotes the container entry in its message and
  keeps it and what it resolved to in `$id` and `$type`.
- Messages end with a full stop.
- The inline override of `src/` names the tool limitation it works around
  (E-077).
- Tests carry `#[Test]` and no `test` prefix (§19.8).
- The tests run against kariricode/http ^6.0.1, and `tools/test-http.sh` pins its 6.0.1 commit with the dependencies it needs.
- Declares KaririCode Specification 4.8.1; the toolchain is kcode 1.9.0.
- The lock moves to kariricode/contract 2.17.1, kariricode/exception 2.2.1,
  kariricode/http 6.0.1 and kariricode/router 6.0.1.

### Added

- An instruction lane (§13.4, E-078; ADR-011): `runtime-request` serves 100
  requests the way the Swoole driver does, through `fromSwoole()`, a
  `RequestCycle` with four sandboxed services and two lifecycle hooks, and
  a JSON response, in the `opcache` and `jit` modes against
  `tools/quality/devkit-instructions.json` with a tolerance of 1%, through
  `composer perf-cachegrind`.
- `tests/Conformance/ExceptionShapeTest.php` and `TestNamesTest.php` keep
  the exceptions to §8.4 and the test names to §19.8 on every run;
  `tests/Unit/Exception/NamedConstructorsTest.php` checks the code, the
  family, the message and the data of every named constructor.

## [5.0.0] — 2026-12-17

The folders of `src/` follow the project structure of the KaririCode
Specification (§31). No behaviour changes: the moved classes keep their
names and their code, and only their namespaces change.

### Changed

- **Breaking:** only the roles of §31 stay at the top of `src/`
  (`Contract`, `ValueObject`, `Core`, `Configuration`, `Exception`,
  `Event`, `Integration`, `Provider`, plus `Enum` and `Attribute`); the
  folders of the domain move under `Core/`. Update the imports:

  | 4.x | 5.0 |
  |---|---|
  | `KaririCode\Runtime\Driver\` | `KaririCode\Runtime\Core\Driver\` |
  | `KaririCode\Runtime\Http\` | `KaririCode\Runtime\Core\Http\` |
  | `KaririCode\Runtime\Lifecycle\` | `KaririCode\Runtime\Core\Lifecycle\` |
  | `KaririCode\Runtime\Sandbox\` | `KaririCode\Runtime\Core\Sandbox\` |

- The tests mirror the new folders.
- Every method call, static call and `new` with three or more arguments
  in `src/` names them (§30): 1 call.
- The tests run against kariricode/http ^5.0, which moved its folders
  the same way.
- The lock moves to kariricode/contract 2.16.1, kariricode/exception
  2.1.12, kariricode/http 5.0.0 and kariricode/router 5.0.0.

### Added

- `tests/Conformance/ProjectStructureTest.php` keeps the folders of
  `src/` and `tests/` to §31, and `NamedArgumentsTest.php` keeps the calls
  to §30, on every run.

## [4.1.0] — 2026-12-12

### Added

- `Runtime::useErrorHandler()` and the read-only `Runtime::$errorHandler`:
  the process-level net, any implementation of kariricode/contract's
  `ErrorHandling\ErrorHandler` (kariricode/error-handling is one). `run()`
  installs it before the driver serves, so a PHP warning in a request
  becomes an exception the request bracket answers, and a fatal error is
  the net's to report and answer (ADR-009).
- `WorkerLifecycle::useErrorHandler()`: with a handler, a failed request is
  reported through it, once and under its correlation ID, in place of the
  PSR-3 error record; the client still gets the generic 500.
- `RuntimeFactory` takes the handler from the container when it is bound
  under `KaririCode\Contract\ErrorHandling\ErrorHandler`; another type
  there fails with RT_9420.
- ADR-009; SPEC-001 §2, §3 and §7; the README's *Error handler* section;
  an integration test under PHP's built-in server with a handler.

### Changed

- Requires kariricode/contract `^2.15` (the error-handling port).
- SECURITY.md: 4.1.x is the supported line; the error handler in the
  threat model, the ASVS map (V16.3.4, V16.5.4) and the hardening
  checklist; Specification 4.6.0.
- QD-V460-COMPLIANCE measured again, on the CI run of pull request #8.

Without a handler nothing changes.

## [4.0.5] — 2026-12-06

First release published from this repository: no 4.0.x was ever
installable (E44). It was prepared in two passes — the deep review of
2026-09-29, whose lists start at "Breaking" below, and the conformance pass
of 2026-11-28 to KaririCode Specification V4.3.3, summarised first.

### Spec V4.3.3 conformance (2026-11-28)

**Breaking**

- Error codes move from RT-9100–9130 to block 9400–9499 (`RtCode`, +300),
  out of kariricode/i18n's block; messages start with `[RT_<code>]` (E54,
  ADR-008).
- `RuntimeException` is the marker interface every exception implements,
  with `$errorCode`; `catch (RuntimeException $e)` works as before. The
  factories live on `ConfigurationException` (Configuration family, an
  `InvalidArgumentException`) and `SandboxException` (Runtime family);
  `sandboxRestoreFailed()` is `SandboxException::restoreFailed()`, which
  keeps the services in `$serviceIds`.
- `WorkerConfig` and `ListenAddress` throw `ConfigurationException`
  (RT_9410, RT_9411) instead of SPL's `InvalidArgumentException`, which it
  extends; `RuntimeFactory` throws `ContainerEntryException`
  (ContainerFailure, RT_9420) instead of `UnexpectedValueException` (E57).
- Rejected values — driver names, environment values, settings, listen
  addresses — stay in `ConfigurationException::$subject`, out of the
  message (E56, E-047).
- `RuntimeServiceProvider` implements `DI\ServiceProvider` of
  kariricode/contract; `register()` takes a `DI\BindableContainer`
  instead of any object (E55, ADR-004).
- Requires `kariricode/contract` ^2.11 and `kariricode/exception` ^2.0.3,
  the first release whose registry records block 9400–9499 as claimed by
  this package; `CodeBlockRegistryTest` no longer accepts it as proposed.
- `composer.lock` is committed; the tools left `require-dev`; `extra.arfa`
  became `extra.kariricode`; the composer scripts are the ecosystem's.

**Changed**

- The quality gates run through KaririCode Devkit with the root configs:
  `composer check` (PER-CS 3.0, PHPStan max with the strict, PHPUnit and
  cognitive rules on `src` and `tests`, Psalm level 1, the complexity
  budgets of §13, the three suites, mutation testing with MSI ≥ 80),
  `composer security` and `composer sbom`; CI runs them on PHP 8.4 and the
  suites on PHP 8.5 with the lowest dependencies (ADR-007). Since
  2026-12-02 the complexity check, the secret scan and the SBOM run from
  KaririCode Devkit 1.3.1 (`kcode complexity`, `kcode secret:scan`,
  `kcode sbom`); the copies in `tools/` are removed (ADR-007, amended).
- The 26 Psalm errors are fixed without behaviour change: `#[\Override]`
  on the driver methods, a typed header-to-`$_SERVER` mapping in
  `HttpMessageFactory::fromSwoole()`, `rawContent()` narrowed in a helper,
  the mean request time in one division, an empty `memory_limit` handled
  before `ini_parse_quantity()` (E58).
- Type docblocks follow the comment criteria C1–C5 of §17; calls with three
  or more arguments name them (§30), except Swoole's server, `PSR7Worker`
  and `ServerRequestCreator`.
- ADR-001–006 follow the canonical layout.

**Added**

- `Exception\RtCode`, `ConfigurationException`, `ContainerEntryException`,
  `SandboxException`.
- The ecosystem conformance suite (`ArfaConformanceTest`, 25 rules, and
  `CodeBlockRegistryTest`); tests for header emission through namespaced
  SAPI seams, the drivers' loops, the lifecycle's records, the sandbox and
  the values: 182 tests, MSI 96.72 %.
- ADR-007 (toolchain), ADR-008 (exceptions), SECURITY.md, CONTRIBUTING.md,
  `docs/quality/QD-V433-COMPLIANCE.md`, the CI workflow.

**Fixed**

- `DriverType::autoDetect()` echoed a non-HTTP `RR_MODE` in its error
  message, and `ListenAddress` the text after an IPv6 literal (E56).

### Breaking (deep review of 2026-09-29, measured with PHP 8.4.12, PHPUnit 11.5, PHPStan 2.x level max)

- `RuntimeDriver::serve()` returns `void` when the worker must stop; `Runtime::run()` exits. Drivers declared `never` remain compatible (ADR-005).
- `Runtime::registerDriver()` / `resetCustomDrivers()` removed — inject custom drivers with `Runtime::boot(driverFactory: …)` (E45).
- `Runtime::sandbox()` → `$runtime->sandbox`; `RequestSandbox::flushCount()` → `$cyclesCompleted`; `registeredServices()` → `$serviceIds` (E46).
- `WorkerConfig::$requestTimeout` and `KARIRICODE_REQUEST_TIMEOUT` removed: no driver honoured them (E47).
- `WorkerConfig::$memoryLimitMb` defaults to 0 in the constructor; `fromEnvironment()` defaults to 80% of `memory_limit` (E48).
- `WorkerEvent::MemoryLimitApproached` → `MemoryLimitExceeded` (`worker.memory_limit_exceeded`) (E50).
- `RuntimeException::sandboxFlushFailed()` → `sandboxRestoreFailed(list<string>, Throwable)`; `HttpMessageFactory::emitError()` → `emitServerError()`.
- Detection: FrankenPHP requires `FRANKENPHP_WORKER`; RoadRunner requires `RR_MODE=http`; Swoole is explicit only; no silent fallback to PHP-FPM (E28–E30, E40).
- `extra.arfa.level` 3 → 1: ARFA 1.3 defines levels 1 and 2 only (E43).

### Added

- `Lifecycle\RequestCycle` — the request bracket shared by every driver.
- `Configuration\Environment` — strict environment parsing (RT-9102); `ValueObject\ListenAddress`; `Enum\RecycleReason`.
- `Provider\RuntimeFactory` — PSR-11 factory reusing the container's `RequestSandbox` (ADR-004).
- Error codes RT-9100, RT-9102, RT-9103.
- Test suites: Unit (97), Integration (5, through PHP's built-in server), Conformance (13, the KaririCode Specification V4.0 checklist); composer scripts `test`, `test-integration`, `test-conformance`, `phpstan`, `cs-check`, `cs-fix`, `quality`.
- ADR-004 (integration boundary), ADR-005 (loop ownership), ADR-006 (Swoole sequential mode); LICENSE; `.php-cs-fixer.dist.php`; `.gitignore`; `.gitattributes`.

### Changed

- `RoadRunnerDriver`: malformed payloads → 400; handler failures → generic 500 through `respond()`; recycling through `stop()` + continue (E31, E32).
- `SwooleDriver`: `enable_coroutine => false`; per-worker state on `workerStart`; requests built by `HttpMessageFactory::fromSwoole()` (E24, E36, E37).
- Garbage collection runs after each response in persistent drivers instead of every 100 sandbox cycles.
- ADR-001–003 rewritten in the canonical format; SPEC-001 rewritten with the E-001–E-012 audit; README without unsourced performance multipliers.

### Fixed

- FrankenPHP workers never recycled — the SAPI discards the callback's return value (E23).
- Handler exceptions were never logged (E25); the provider and the runtime used different sandboxes (E26).
- Swoole kept only the last `Set-Cookie` (E27); IPv6 listen addresses could not bind (E42).
- `202 Accepted` + `Location` was sent as `302 Found`; stray output lost the status and headers when `output_buffering=0` (E33, E34 — both measured through a real SAPI).
- Response bodies were loaded whole into memory (E35).
- Metrics: PHP-FPM reported one request before serving; the mean ignored failed requests; failures did not count toward `maxRequests` (E38, E39).
- `RequestSandbox::after()` stopped at the first failing restore (E41).
- The package could not be installed: `kariricode/framework` is not on Packagist (E44).
- Empty brace-expansion directories and a scratch `tasks/` directory shipped since the original upload (E52).

## [4.0.4]

### Fixed

- Removed dead code: `RoadRunnerConfig`, four unreachable exception factories, `WorkerEvent::Reloading` (E17–E19); documentation aligned with the code (E20–E22).

## [4.0.3]

### Fixed

- Custom-driver key validation, exhaustive-match typing, IPv6-aware listen parsing, environment read from `$_ENV`/`$_SERVER`/`getenv()` (E12–E16).

## [4.0.2]

### Fixed

- Failure-rate denominator, PHP-FPM failure tracking, Swoole body/upload handling, generic error bodies, memory-based recycling, `fromEnvironment()` instead of `fromArray()` (E1–E11).
