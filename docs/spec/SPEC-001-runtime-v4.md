# SPEC-001 — KaririCode\Runtime

| Field | Value |
|---|---|
| Package | `kariricode/runtime` |
| Version | 6.3.0 |
| Architecture | ARFA 1.3 — **Level 1 (Core)**: P1, P4, P5 |
| Code quality | KaririCode Specification 4.11.0 ([QD-V4110-COMPLIANCE](../quality/QD-V4110-COMPLIANCE.md)) |
| Error codes | RT 9400–9499 (`RtCode`, kariricode/exception) |
| PHP | ^8.4 |
| Runtime dependencies | PSR (container, http-message, http-server-handler, log), kariricode/contract (DI ports, the error-handling port), kariricode/exception (family bases) |

## 1. Overview

Runs one PSR-15 request handler under four execution models without code changes: FrankenPHP worker mode, RoadRunner (http plugin), Swoole, and classic request-per-execution SAPIs (PHP-FPM, CGI, mod_php, FrankenPHP classic mode). Persistent drivers keep the application booted between requests; `RequestSandbox` restores request-scoped state after each request so nothing leaks into the next one.

The runtime declares **ARFA Level 1**: its own code requires P1, P4 and P5. It is the persistent runtime that Level 2 components require, but it does not implement reactive flow composition (P2) or a MAPE-K adaptation loop (P3).

## 2. Architecture

```
Runtime::boot(config, logger, sandbox, driverFactory)
  ├─ WorkerConfig::fromEnvironment()  → Environment ($_ENV → $_SERVER → getenv)
  ├─ DriverType detection             → FRANKENPHP_WORKER | RR_MODE=http | PHP-FPM
  ├─ isAvailable() before construction → RT_9401 (no fallback)
  └─ driver->configure(config)

Runtime::useErrorHandler(errorHandler)   optional: the process-level net (ADR-009)

Runtime::run(handler): never
  └─ errorHandler?->install()          before serving; idempotent
  └─ driver->serve(handler)            transport loop, returns on stop
       └─ RequestCycle::run(handle, respondWithServerError)
            RequestBegin → sandbox.before() → handle()
              └─ Throwable → errorHandler->report() when set, else PSR-3 error {exception}
                           → RequestFailed → generic 500
            → account (served, ns) → sandbox.after() [restore all] → RequestEnd
       gc_collect_cycles()             after the response
       WorkerConfig::recycleReason()   decision outside the transport callback
  └─ exit(0)
```

## 3. Contracts

| Contract | Methods | Notes |
|---|---|---|
| `RuntimeDriver` | `static isAvailable()`, `configure()`, `serve(): void`, `metrics()` | `serve()` returns when the worker must stop; `never` implementations remain compatible |
| `Sandboxable` | `snapshot()`, `restore()` | Public API consumed by other components (e.g. tenancy registry); unchanged |
| `WorkerLifecycleHook` | `onWorkerEvent(WorkerEvent)` | Failing hooks are logged and skipped |
| kariricode/contract `ErrorHandling\ErrorHandler` | `install()`, `report(): Incident` | Consumed, optional (4.1.0, ADR-009): `run()` installs it; a failed request is reported through it, once, in place of the PSR-3 error record; `RuntimeFactory` takes it from the container under the contract's name |

## 4. Driver Matrix

| Driver | Detection | Loop | Recycle | Failure answer |
|---|---|---|---|---|
| FrankenPHP | `frankenphp_handle_request()` + `FRANKENPHP_WORKER` | `while (frankenphp_handle_request($cb))`, `ignore_user_abort(true)` | `break` after response (maxRequests, memoryLimitMb) | SAPI emitter, generic 500 |
| RoadRunner | `RR_MODE === 'http'` (other modes → RT_9401) | `waitRequest()` until null | `stop()` + continue handshake (maxRequests, memoryLimitMb) | `respond(500)`; malformed payload → 400 |
| Swoole | never detected (explicit only) | `Server::start()`, `enable_coroutine => false` | native `max_request` (maxRequests only) | `Response::end()` 500 while the response is writable |
| PHP-FPM | default | one request | php-fpm `pm.max_requests` | SAPI emitter, generic 500 |

## 5. Request Cycle Guarantees

1. `RequestBegin` and `RequestEnd` are emitted once per request, `RequestEnd` even when restoration fails.
2. Every served request counts toward `requestsServed`, `maxRequests` and `avgRequestMs` (mean over handled + failed).
3. A handler exception is logged at `error` with the Throwable under the PSR-3 `exception` key, emits `RequestFailed`, and is answered with `{"error":"Internal Server Error"}`. Details never reach the client (CWE-209, OWASP A05:2021). The answer does not depend on the logger, the error handler or a hook: what they throw is caught (§8).
4. `RequestSandbox::after()` restores every service, then raises RT_9430 if any failed; the exception ends the worker. A service registered between `before()` and `after()` is captured by `register()` and restored with the others; an identifier that `before()` captured keeps that snapshot when its service is replaced; no snapshot outlives `after()` (ADR-012). What a service held before it was registered is taken as clean.
5. Requests in one process are strictly sequential (precondition of the sandbox; Swoole enforces it with `enable_coroutine => false`).

## 6. Environment Variables

| Variable | Default | Applies to | Parsing |
|---|---|---|---|
| `KARIRICODE_RUNTIME_DRIVER` | detected | all | case-insensitive; unknown → RT_9400 |
| `KARIRICODE_MAX_REQUESTS` | 500 | FrankenPHP, RoadRunner, Swoole | integer; malformed → RT_9402; 0 = never |
| `KARIRICODE_MEMORY_LIMIT_MB` | 80% of `memory_limit` (0 if -1) | FrankenPHP, RoadRunner | integer; 0 = disabled |
| `KARIRICODE_WORKERS` | 4 | Swoole | integer ≥ 1 |
| `KARIRICODE_LISTEN` | `0.0.0.0:8000` | Swoole | `host:port`, `[ipv6]:port`; port 1–65535 |
| `KARIRICODE_HTTP2` | true | Swoole | true/false, 1/0, on/off, yes/no |

The source is the process environment, an explicit map or the application's `EnvironmentResolver` (kariricode/contract), given to `Environment` or to `RuntimeServiceProvider`; parsing is the same for the three.

Worker count for other runtimes is configured in the server: Caddyfile `worker { num }`, `.rr.yaml` `pool.num_workers`, `pm.max_children`. Request timeouts likewise belong to the server (Caddy, RoadRunner `supervisor.exec_ttl`, FPM `request_terminate_timeout`).

## 7. Error Model

| Code | Named constructors | Thrown by | Reaches client |
|---|---|---|---|
| RT_9400 | `UnknownDriverException::fromEnvironment` | `DriverType::fromEnvironment()` | no (boot) |
| RT_9401 | `DriverUnavailableException::frankenPhpWorker`, `frankenPhpSapi`, `roadRunnerHttp`, `roadRunnerNotHttp`, `swoole`, `phpFpm` | `Runtime::boot()`, `DriverType::autoDetect()` (non-HTTP `RR_MODE`), drivers used outside their SAPI | no (boot) |
| RT_9402 | `InvalidEnvironmentValueException::notAnInteger`, `notABoolean` | `Environment::integer()` / `boolean()` | no (boot) |
| RT_9403 | `MissingDependencyException::httpMessages` | `HttpMessageFactory` without kariricode/http | no (boot) |
| RT_9410 | `InvalidWorkerSettingException::belowOne`, `negative` | `WorkerConfig` constructor | no (boot) |
| RT_9411 | `InvalidListenAddressException::unterminatedIpv6`, `textAfterIpv6`, `missingHost`, `portOutOfRange` | `ListenAddress::fromString()` | no (boot) |
| RT_9420 | `ContainerEntryException::unexpectedType` | `RuntimeFactory` | no (boot) |
| RT_9430 | `SandboxException::restoreFailed` | `RequestSandbox::after()` | no (ends the worker) |
| RT_9440 | `ResponseNotSentException::refusedBySwoole` | `SwooleDriver` | no (logged; the client gets no body) |

Every exception implements the marker `RuntimeException` and extends the kariricode/exception base of one family: Configuration (the six classes of 9400–9411, which implement the interface `ConfigurationException`), ContainerFailure (`ContainerEntryException`) and Runtime (`SandboxException`). Each code has its own final class, built only by its named constructors, one per rule (ADR-010). A rejected value stays out of the message, in a typed property of its class (E-047; ADR-008, ADR-010).

With an error handler (4.1.0, ADR-009), what the runtime does not catch is the net's: `run()` installs it, so a PHP error that `error_reporting()` lets through is thrown as an `ErrorException` where it happens, and the request bracket answers it like any other failure; a fatal error and a Throwable that leaves the driver's loop are reported and answered by the net. A failed request is reported through the net once, under its correlation ID; the generic 500 does not carry the ID.

## 8. Lifecycle Events and Observability (P5)

| Event | Value | Emitted |
|---|---|---|
| `Started` | `worker.started` | once per worker process (Swoole: per forked worker) |
| `RequestBegin` | `worker.request_begin` | before each request |
| `RequestFailed` | `worker.request_failed` | handler threw |
| `RequestEnd` | `worker.request_end` | after each request, always |
| `MemoryLimitExceeded` | `worker.memory_limit_exceeded` | memory recycle |
| `Stopping` | `worker.stopping` | every exit path (recycle, server shutdown) |

PSR-3 records: `error` (handler failure without an error handler, hook failure, with `exception`), `warning` (malformed RoadRunner payload), `info` (recycle reason, memory, uptime), `debug` (every event). When the logger or the error handler itself throws, that record is lost and the worker goes on; the first such failure of a worker (under PHP-FPM, of a request) is named in PHP's error log by class, file and line, without its message. `RuntimeResult` provides handled/failed counts, failure rate, uptime, peak memory and mean duration. Traces and profiles are delegated to hooks and PSR-15 middleware: the package stays free of non-PSR dependencies.

## 9. HTTP Boundary

**Requests.** FrankenPHP and PHP-FPM use `ServerRequest::fromGlobals()`. Swoole arrays are reshaped into `$_SERVER` conventions (uppercase keys, `HTTP_*` headers, `CONTENT_TYPE`/`CONTENT_LENGTH`) and passed to `ServerRequest::fromServer()` for the protocol version. `UploadedFile::treeFromGlobals()` normalises both `$_FILES` layouts; failed uploads become `UploadedFile` objects carrying their error code.

**SAPI emission** (FrankenPHP, PHP-FPM), after laminas-httphandlerrunner:

1. `fromGlobals()` records the output-buffer level and opens a request buffer; stray output is discarded before emission (with `output_buffering=0`, the default without php.ini, one stray byte would otherwise send the headers). A buffer that PHP does not let go (`ob_gzhandler` after its first flush, or one opened without `PHP_OUTPUT_HANDLER_REMOVABLE`) stays open, and what it holds is the beginning of the body.
2. Headers are sent with the status as `header()`'s third argument; the first value replaces, except `Set-Cookie`, which always appends. `http_response_code()` is set last: PHP turns a `Location` response into 302 unless the status is already 201/3xx.
3. The body streams in 8 KiB chunks after `rewind()`; nothing is sent twice once headers are out.
4. When the body fails while it is sent and no output has left PHP, `emit()` removes the headers it had set, by name, and `emitServerError()` empties the output buffer, where PHP lets it be cleaned, before it writes the generic 500. With `zlib.output_compression` on, PHP does not let go of what it has compressed (from 16 KiB on, or from the size the setting names), and the generic 500 stands after it. Headers of other names, set with `header()` by the front controller or the application, stay. Once output has left PHP (with `output_buffering=0` from the first chunk on, else when that buffer is full), the response is cut and nothing more is sent.

**Swoole emission.** The driver reads the whole body, then sets the status and the headers, each with the list of its values, and `end()` sends all of it: a body that fails leaves nothing in the generic 500. When `end()` returns false because Swoole refuses the content (error 1203, larger than `output_buffer_size` in process mode), the request fails with RT_9440; when it does because the client has left, the request counts as handled.

## 10. Server Configuration

**FrankenPHP (worker mode)** — without the `worker` directive FrankenPHP runs in classic mode and the PHP-FPM driver is used:

```caddyfile
{
	frankenphp {
		worker {
			file ./public/index.php
			num 4
		}
	}
}

:8000 {
	root * public/
	php_server
}
```

**RoadRunner** — RoadRunner sets `RR_MODE=http` for http workers:

```yaml
version: "3"
server:
  command: "php public/index.php"
http:
  address: "0.0.0.0:8000"
  pool:
    num_workers: 4
    max_jobs: 500
```

**Swoole** — `KARIRICODE_RUNTIME_DRIVER=swoole php public/index.php` (listen address, workers and HTTP/2 from §6).

## 11. ARFA 1.3 Principles

| Principle | Status | Evidence |
|---|---|---|
| P1 Immutable State | ✅ | readonly value objects; request state restored by `RequestSandbox`; no static state |
| P2 Reactive Flow Composition | — (L2) | not implemented; not required at L1 |
| P3 Adaptive Context Awareness | — (L2) | recycling reacts to memory, but is a single rule, not a MAPE-K loop |
| P4 Protocol Agnosticism | ✅ | PSR-7/15 boundary; drivers are edge adapters; the handler never sees transport types |
| P5 Continuous Observability | ✅ (logs, metrics, events) | PSR-3 with `exception` key, lifecycle events, `RuntimeResult`; traces/profiles via hooks |

## 12. ARFA 1.3 Errata Compliance (E-001–E-012)

| Erratum | Rule | Status |
|---|---|---|
| E-001 | No `toArray`/`fromArray`/`jsonSerialize` | ✅ conformance rule 5 |
| E-002 | No `set` hooks on readonly properties | ✅ readonly classes have no hooks; the two hooks are `get`-only on non-readonly classes |
| E-003 | Backed enums only for external contracts | ✅ `DriverType` (env literal), `WorkerEvent` (log/metric labels); `RecycleReason` is pure — rule 7 |
| E-004 | Named constructors on value objects | ✅ `ListenAddress::fromString`, `SandboxSnapshot::capture`, `WorkerConfig::fromEnvironment`; deviation §13 |
| E-005 | Documentation criteria C1–C5 | ✅ every type's docblock states its role, preconditions, thread-safety, side effects, an example and references (conformance rule) |
| E-006 | Automated verification | ✅ `composer check` runs the eight gates of Spec V4.3.3 §29.1; measured in QD-V433 — §14 |
| E-007 | Hooks: computed values only | ✅ `RequestSandbox::$serviceIds`, `RequestCycle::$requestsServed`; time-dependent values stay methods |
| E-008 | Type taxonomy | ✅ value objects: `WorkerConfig`, `ListenAddress`, `RuntimeResult`, `SandboxSnapshot`, `Environment`; entities with asymmetric visibility: `RequestSandbox`, `RequestCycle` |
| E-009 | Declared conformance level | ✅ `extra.kariricode.arfa.level = 1` (4.0.4 declared a non-existent level 3) |
| E-010 | Canonical version | ✅ ARFA 1.3 / KaririCode Specification 4.11.0 |
| E-011 | PayloadState history | N/A |
| E-012 | AdaptiveContext budget | N/A |

## 13. Spec V4.3.3 Rules → Conformance Suite

`tests/Conformance/ArfaConformanceTest` (25 rules) and `CodeBlockRegistryTest` (3); QD-V433 §3 maps each rule to its section of the Spec.

| Area | Rules (test methods) |
|---|---|
| Files | `everySourceFileIsStrictAndDeclaresExactlyOneNamedType`, `docblocksMeetTheFiveCommentCriteria`, `sectionMarkersAreSeventyTwoColumnsWide`, `everyDirectoryIsANamespaceSegment` |
| Types | `concreteClassesAreFinal`, `valueObjectsSnapshotsAndConfigurationAreFinalReadonly`, `readonlyClassesDeclareNoPropertyHooksPerErrataE040`, `classConstantsAreTyped`, `inheritanceInsideThePackageIsAtMostTwoLevelsDeep`, `noTypeKeepsMutableStaticState`, `namesAndMethodsAvoidTheForbiddenPatterns`, `publicMethodsAreNotAccessors`, `regexesAnchorTheEndWithBackslashZ`, `callSitesWithThreeOrMoreArgumentsNameThem`, `contractsAreInterfaces`, `httpMessageTypesStayOnTheTransportSide`, `enumsArePureUnlessAnExternalContractNeedsABackingType` |
| Errors | `errorCodesAreUniqueAndInsideTheReservedBlock`, `exceptionsAreBuiltOnlyByTheirNamedConstructors`, `everyConcreteExceptionBelongsToExactlyOneContractFamily`; `CodeBlockRegistryTest` against CODE-BLOCKS.md of kariricode/exception |
| Package and supply chain | `composerDeclaresArfaAsvsAndSpecVersions`, `composerExposesTheQualityGates`, `supplyChainIsPinned` |
| Documentation | `documentationFollowsTheCanonicalLayout`, `documentationAndSourcesCiteTheCurrentSpec` |

**Documented deviations**

- `Runtime::boot()` is a static constructor with arguments on a non-value object. It is the composition root and the ecosystem's entry point; the private constructor keeps a single construction path.
- `RuntimeServiceProvider` implements the `ServiceProvider` port of kariricode/contract and registers into a `BindableContainer` (ADR-004).

## 14. Quality Gates

| Gate | 4.0.4 as delivered | 4.0.5 review (2026-09-29, PHP 8.4.12) | Spec V4.3.3 conformance (2026-11-28, PHP 8.4.28) |
|---|---|---|---|
| `composer install` | fails (`kariricode/framework` not on Packagist) | ok | ok, from the committed lock |
| PHPUnit | 2 errors, 1 skipped test hiding 1 failure | Unit 97 · Integration 5 · Conformance 13 — all green, random order | Unit 149 · Integration 5 · Conformance 28 — all green, random order |
| PHPStan level max | 71 errors (5 dead ignore patterns) | 0 errors on `src` + `tests`, no ignore patterns | 0 errors, plus the strict, PHPUnit and cognitive rules |
| Psalm level 1 | — | — | 0 errors, two scoped suppressions (ADR-007) |
| Coding standard | no config | 0 files to fix (house ruleset) | 0 of 63 files to fix (PER-CS 3.0) |
| Complexity (§13) | — | — | 107 methods, 1 accepted breach |
| Mutation (Infection) | — | — | MSI 96.72 % (457 mutants) |
| `composer security` | — | `composer validate --strict` only | valid, no advisories in either lock, no secrets |

The last column is the QD-V433 record; CI confirms it on PHP 8.4 and, with the lowest dependencies, on PHP 8.5.

## 15. File Inventory

| Directory | Files | Contents |
|---|---:|---|
| `src/Configuration` | 1 | Environment |
| `src/Contract` | 3 | RuntimeDriver, Sandboxable, WorkerLifecycleHook |
| `src/Core/Driver` | 4 | FrankenPhpDriver, PhpFpmDriver, RoadRunnerDriver, SwooleDriver |
| `src/Enum` | 3 | DriverType, RecycleReason, WorkerEvent |
| `src/Exception` | 12 | RtCode, RuntimeException (marker), ConfigurationException (interface), UnknownDriverException, DriverUnavailableException, InvalidEnvironmentValueException, MissingDependencyException, InvalidWorkerSettingException, InvalidListenAddressException, ContainerEntryException, SandboxException, ResponseNotSentException |
| `src/Core/Http` | 1 | HttpMessageFactory |
| `src/Core/Lifecycle` | 2 | RequestCycle, WorkerLifecycle |
| `src/Provider` | 2 | RuntimeFactory, RuntimeServiceProvider |
| `src/Core/Sandbox` | 2 | RequestSandbox, SandboxSnapshot |
| `src/ValueObject` | 3 | ListenAddress, RuntimeResult, WorkerConfig |
| `src` | 1 | Runtime |
| **src total** | **34** | |
| `tests` | 50 | Unit (19), Integration (2 + 2 front controllers), Conformance (6), fixtures and stand-ins for the servers (20), bootstrap |
| `docs` | 17 | ADR-001–012, SPEC-001, four quality records |
| root | 17 | README, CHANGELOG, CONTRIBUTING, SECURITY, LICENSE, composer.json, composer.lock, devkit.php, phpunit.xml.dist, phpstan.neon, psalm.xml, infection.json5, .php-cs-fixer.dist.php, .gitignore, .gitattributes, `.github/workflows/ci.yml`, `tools/` (complexity, SBOM, secret scan) |
| `stubs` | 1 | FrankenPHP function signature for static analysis |

## 16. Component Errata

### 16.1 History (4.0.2–4.0.4)

| ID | Severity | Defect | Resolution |
|---|---|---|---|
| E1 | CRITICAL | `failureRate()` divided by successes | denominator handled + failed |
| E2 | HIGH | PHP-FPM reported 0 failures | failure flag (superseded by E38) |
| E3 | HIGH | Swoole read the raw body twice | single read |
| E4 | HIGH | Swoole files passed raw to PSR-7 | conversion (superseded by E36) |
| E5 | MEDIUM | unused `RoadRunnerConfig` parameter | removed |
| E6 | HIGH | message factory built for every driver | lazy creation |
| E7 | HIGH | `WorkerConfig::fromArray()` (E-001) | `fromEnvironment()` |
| E8 | MEDIUM | provider typed PSR-11 but called `bind()` | `object` (refined by ADR-004) |
| E9 | HIGH | error body leaked exception messages | generic body |
| E10 | HIGH | no memory-based recycling | `memoryLimitMb` (default corrected by E48) |
| E11 | MEDIUM | static driver map leaked between tests | reset hook (superseded by E45) |
| E12 | CRITICAL | custom drivers unreachable | key validation (superseded by E45) |
| E13 | MEDIUM | nullable return on an exhaustive match | non-null |
| E14 | MEDIUM | IPv6 listen split on the first colon | bracket-aware (completed by E42) |
| E15 | HIGH | environment read from `$_ENV` only | `$_ENV` → `$_SERVER` → `getenv()` |
| E16 | LOW | no-op expressions in Swoole driver | removed |
| E17 | HIGH | dead `RoadRunnerConfig` value object | removed |
| E18 | HIGH | four unreachable exception factories | removed |
| E19 | MEDIUM | `WorkerEvent::Reloading` never emitted | removed |
| E20 | LOW | contract doc referenced a non-existent `flush()` | corrected |
| E21 | LOW | changelog notes inside docblocks | removed |
| E22 | DOC | `memoryLimitMb` ignored by Swoole, undocumented | documented |

### 16.2 4.0.5 deep review (measured with a real toolchain)

| ID | Severity | Defect | Resolution |
|---|---|---|---|
| E23 | CRITICAL | FrankenPHP never recycled: the callback's `false` is discarded by the SAPI | decision in the loop (ADR-005) |
| E24 | CRITICAL | Swoole coroutines interleaved requests and corrupted sandbox state | `enable_coroutine => false` (ADR-006) |
| E25 | CRITICAL | handler exceptions were never logged; docblock claimed stderr | PSR-3 `error` with `exception` |
| E26 | CRITICAL | provider and runtime used different `RequestSandbox` instances | `RuntimeFactory` passes the container's sandbox |
| E27 | CRITICAL | Swoole kept only the last `Set-Cookie` | one `header()` call with all values |
| E28 | HIGH | FrankenPHP detected in classic mode | requires `FRANKENPHP_WORKER` |
| E29 | HIGH | Swoole detected from the extension (present in FPM images) | explicit selection only |
| E30 | HIGH | any `RR_MODE` selected the HTTP driver | `=== 'http'`; other modes RT_9401 |
| E31 | HIGH | RoadRunner sent `(string) $e` with trace; no 400 for malformed payloads | generic 500 via `respond()`, 400, PSR-3 |
| E32 | HIGH | RoadRunner recycle exited without the stop handshake | `stop()` + continue |
| E33 | HIGH | `202 Accepted` + `Location` became `302 Found` (measured) | status on every `header()`, set last |
| E34 | HIGH | stray output lost status/headers with `output_buffering=0` (measured) | request buffer opened by `fromGlobals()` |
| E35 | HIGH | whole body cast to string; no `headers_sent()` guard | 8 KiB streaming; guard |
| E36 | HIGH | Swoole: lowercase server params, no protocol version, failed upload → 500, nested uploads dropped | `fromSwoole()` via kariricode/http |
| E37 | HIGH | Swoole `Started` emitted in the master; metrics clock inherited from it | per-worker state on `workerStart` |
| E38 | HIGH | PHP-FPM reported 1 handled request before serving (hidden by a skipped test) | shared `RequestCycle` |
| E39 | HIGH | mean duration divided by successes; failures ignored by `maxRequests` | every served request counts |
| E40 | HIGH | driver built before `isAvailable()`; FPM availability ignored kariricode/http; silent fallback | check first, no fallback |
| E41 | HIGH | `after()` stopped at the first failing restore | restore all, then RT_9430 |
| E42 | HIGH | IPv6 listen kept brackets and opened an IPv4 socket | `ListenAddress`, `SWOOLE_SOCK_TCP6` |
| E43 | HIGH | `extra.arfa.level = 3` (ARFA 1.3 defines 1 and 2) | level 1 |
| E44 | HIGH | package not installable; tooling absent from `require-dev` | resolvable dev dependencies and scripts |
| E45 | MEDIUM | process-global driver registry | `driverFactory` injection |
| E46 | MEDIUM | accessor methods `flushCount()`, `registeredServices()`, `sandbox()` | `$cyclesCompleted`, `$serviceIds`, `$sandbox` |
| E47 | MEDIUM | `requestTimeout` advertised, honoured by no driver | removed |
| E48 | MEDIUM | 128 MB default equal to PHP's default `memory_limit` | 80% of `memory_limit` |
| E49 | MEDIUM | lenient parsing (`HTTP2=1` → false, garbage → 0, `ValueError`) | strict `Environment`, RT_9400/RT_9402 |
| E50 | MEDIUM | `MemoryLimitApproached` fired when the limit was exceeded | `MemoryLimitExceeded` |
| E51 | LOW | literal double backslash in a log message; OWASP A01 cited for error leaks | fixed; A05:2021 / CWE-209 |
| E52 | DOC | empty brace-expansion directories and a scratch `tasks/` directory shipped since the original upload | removed; conformance rule 2 |
| E53 | DOC | Caddyfile example without worker mode; Octane misattribution; unsourced performance multipliers | corrected or removed |

Refuted during review: OpenSwoole incompatibility — v22 keeps the `\Swoole` namespace supported.

### 16.3 Spec V4.3.3 conformance (2026-11-28)

| ID | Severity | Finding | Resolution |
|---|---|---|---|
| E54 | HIGH | error codes RT-9100–9130 sat in kariricode/i18n's block of the ecosystem registry | `RtCode`, block 9400–9499, codes moved by +300 (ADR-008) |
| E55 | MEDIUM | `RuntimeServiceProvider::register()` took the container as `object` and called `bind()` behind a PHPStan suppression | implements `DI\ServiceProvider` of kariricode/contract and binds into a `DI\BindableContainer` (ADR-004) |
| E56 | MEDIUM | exception messages echoed rejected driver names, environment values, `RR_MODE`, settings and addresses | rejected values in `ConfigurationException::$subject`; identifiers quoted (E-047) |
| E57 | LOW | value objects and `RuntimeFactory` threw SPL exceptions without a code or a family | `ConfigurationException` (RT_9410, RT_9411) and `ContainerEntryException` (RT_9420) |
| E58 | LOW | 26 Psalm level-1 errors, one parameter breach of §13, 19 files off PER-CS 3.0 | fixed without behaviour change; two Psalm reports scoped to one symbol each, the breach accepted (ADR-007) |
| E59 | DOC | no CI, Psalm, mutation testing, SECURITY.md, CONTRIBUTING.md or quality record; docblocks without the comment criteria | added; the conformance suite checks them |

## 17. References

- FrankenPHP worker mode — https://github.com/php/frankenphp/blob/main/docs/worker.md
- FrankenPHP issue #2186 — https://github.com/php/frankenphp/issues/2186
- Symfony Runtime 7.4 FrankenPHP runner — https://github.com/mttsch/symfony/commit/b81d09db36c9607e222f0f65e26677cac634f15f
- php-runtime FrankenPHP runner — https://github.com/php-runtime/runtime/pull/178/files
- RoadRunner quick start — https://github.com/roadrunner-server/docs/blob/master/intro/quick-start.md
- RoadRunner worker environment — https://docs.roadrunner.dev/docs/php-worker/environment
- Spiral dispatchers — https://spiral.dev/docs/framework-dispatcher
- Swoole `enable_coroutine` — https://github.com/swoole/swoole-wiki/blob/master/doc/2.3.51%20-%20enable_coroutine.md
- quioteframework/worker-swoole — https://github.com/quioteframework/worker-swoole
- OpenSwoole `Response::header()` — https://openswoole.com/docs/modules/swoole-http-response-header
- OpenSwoole releases — https://github.com/openswoole/ext-openswoole/releases
- kariricode/contract ADR-012 (the error-handling port) — https://github.com/KaririCode-PHP/contract/blob/main/docs/adr/ADR-012-the-error-handling-port.md
- KaririCode Specification ADR-001 (protocol-agnostic error model), decision 6 — https://github.com/KaririCode-PHP/specification/blob/main/adr/ADR-001-protocol-agnostic-error-model.md
- utopia-php/http PR #258 — https://github.com/utopia-php/http/pull/258
- PHP `header()` — https://www.php.net/manual/en/function.header.php
- kariricode/http — https://github.com/KaririCode-PHP/http
- laminas-httphandlerrunner — https://github.com/laminas/laminas-httphandlerrunner
- PSR-3, PSR-7, PSR-11, PSR-15 — https://www.php-fig.org/psr/
- CWE-209 — https://cwe.mitre.org/data/definitions/209.html
- OWASP A05:2021 — https://owasp.org/Top10/A05_2021-Security_Misconfiguration/
- kariricode/contract (DI ports) and kariricode/exception (family bases, CODE-BLOCKS.md) — https://github.com/KaririCode-PHP

---

*KaririCode\Runtime 6.3.0 — ARFA 1.3 Level 1 · KaririCode Specification 4.11.0*
*© 2025-2026 Walmir Silva. MIT License. Patent Pending.*
