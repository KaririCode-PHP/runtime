# Security Policy — kariricode/runtime

Part of the KaririCode Framework. Security baseline: OWASP ASVS 5.0, target
level 2 (`extra.kariricode.asvs` in `composer.json`), KaririCode
Specification 4.11.0 §20–§24 and §32.

## Policy boundaries

This policy covers official KaririCode releases and this repository's
published material. An upstream flaw is in scope even if first found in a
downstream application. Use synthetic data in reports; do not send credentials,
customer data, or production dumps.

Application teams review their integrations and operate their own deployments.
This policy does not offer incident response for third-party systems, a fixed
service level, or any additional warranty. It does not change the applicable
license, separate written agreements, or rights and obligations under
applicable law. This policy is not permission to test any system.

## Reporting a vulnerability

E-mail [security@kariricode.org](mailto:security@kariricode.org) with a description, the affected
version and a minimal reproduction. Do not open a public issue for
vulnerabilities.

## Risk-based remediation targets

For supported releases, a confirmed vulnerability in this package, in a runtime
dependency or in the tools that build a release is corrected within these
calendar days, counted from the day its severity is confirmed (ASVS 5.0 V15.1.1):

| Priority | Remediation target |
|---|---|
| Critical or actively exploited | Immediate triage; within 7 days |
| High | Within 30 days |
| Medium | Within 90 days |
| Low | Within 180 days |

They are targets, not guarantees. Specification §24.6 applies as well: a report is
acknowledged within 7 days and triaged within 14, in private, and disclosure is
coordinated. A stricter deadline of another policy comes first. An exception
records its reason, the mitigation, an owner and an expiry date.

## Supported Versions

| Version | Status |
|---|---|
| 6.x | Supported |
| < 6.0 | Not supported |

## Threat Model

The runtime sits between a server — FrankenPHP, RoadRunner, Swoole or a
classic SAPI — and the application's PSR-15 handler, in a process that
usually serves many requests. Requests are hostile; the server parses
HTTP and hands them over. The environment comes from the deployment and is
validated before use. The handler and the services it registers are
trusted code.

```
server ──► driver ──► HttpMessageFactory ──► PSR-7 request ──► handler
              │                                                   │
              └── RequestCycle: sandbox before/after, events, generic 500 ◄──┘
environment (KARIRICODE_*) ──► Environment ──► WorkerConfig ──► recycling
```

| Threat | Control in this package | Residual risk | ASVS 5.0 |
|---|---|---|---|
| Request state reaching the next request (tenant, identity, locale) | `RequestSandbox` snapshots every registered `Sandboxable` before a request, or when it is registered during one, and restores all of them after it; a failed restore ends the worker (RT_9430); Swoole runs without coroutines, so requests in one process never interleave (ADR-002, ADR-006, ADR-012) | A service that is not registered, and static or global state in application code, keep what the last request left; what a service held before it was registered is taken as clean | V14 Data Protection, V15 Secure Coding and Architecture |
| Error details reaching clients | A handler failure is answered with a fixed JSON 500, which carries nothing of a response that failed before output left PHP, and logged under PSR-3's `exception` key or, with an error handler, reported through it once under a correlation ID (ADR-009); a malformed RoadRunner payload gets a 400 | The logger's sink, or the error handler's reporter, receives the details and must protect them; output the application already flushed cannot be recalled, so `emitServerError()` then sends nothing more; what `zlib.output_compression` has compressed, from 16 KiB on, stays in front of the 500 | V16.5 Error Handling |
| Warnings and fatal errors in a request | With an error handler, `run()` installs it before the driver serves: a warning becomes an `ErrorException` the request bracket answers with the generic 500, and a fatal error is the handler's to report and answer (ADR-009) | Without one, PHP's own handlers stay: a warning does not fail the request, and what a fatal error shows depends on `display_errors`, which must be off in production | V16.5 Error Handling |
| Corrupted responses from stray output | `fromGlobals()` opens a buffer that `emit()` discards; the status travels with every `header()` call, so a `Location` header cannot turn a 202 into a 302 (E33) | Output the application flushes itself (`ob_flush()`, `flush()`) before `emit()` reaches the client, and so does what a buffer holds that PHP does not let go, such as `ob_gzhandler` after a flush | V15 Secure Coding and Architecture |
| Header injection and lost headers | Headers come from PSR-7 messages, whose implementation (kariricode/http) rejects CR and LF; PHP's `header()` refuses a value with a new line; Swoole receives each header's values as one list, so every `Set-Cookie` is sent (E27) | A PSR-7 implementation that skips validation still meets PHP's and Swoole's own refusal | V1 Encoding and Sanitization |
| Memory exhaustion in long-running workers | Recycling by request count and, except under Swoole, by memory, by default at 80 % of `memory_limit`; garbage collection after each response; `ignore_user_abort(true)` in FrankenPHP so aborted connections cannot wedge a worker (ADR-003, ADR-005) | One request can still reach `memory_limit`; request timeouts and process limits belong to the server (Caddy, the RoadRunner supervisor, `pm.max_requests`) | V15 Secure Coding and Architecture |
| Misconfiguration at boot | No fallback driver (RT_9401); strict environment parsing (RT_9402); worker settings and the listen address checked (RT_9410, RT_9411); rejected values kept in typed properties (`$value`, `$listen`, `$setting`, `$name`), never in messages (E-047) | Swoole binds `0.0.0.0:8000` unless `KARIRICODE_LISTEN` says otherwise: keep it behind a proxy or bind an internal address | V13 Configuration |
| Spoofed client addresses | `REMOTE_ADDR` comes from the server (the SAPI, or Swoole's `remote_addr`); `X-Forwarded-For` stays an ordinary header | Applications behind a proxy must resolve the client address with a trusted-proxy middleware of their own | V4 API and Web Service |
| HTTP parsing | None by design: the server parses HTTP, and the runtime builds PSR-7 messages from what it receives | The server's parser is the attack surface; keep it updated | V4 API and Web Service |

## ASVS 5.0 requirement map

The target is level 2 (`extra.kariricode.asvs`). ASVS verifies applications, so each
row names what the package does toward a requirement and what stays with the
application; the threat model above gives the reasoning. Requirement texts:
[OWASP ASVS 5.0.0](https://github.com/OWASP/ASVS/tree/v5.0.0).

| Requirement | Level | What the package does | Left to the application | Evidence |
|---|---|---|---|---|
| V14.2.2 sensitive data in server components | 2 | `RequestSandbox` snapshots every registered `Sandboxable` before a request, or when it is registered during one, and restores all of them after it, failures included, so request state (identity, tenant, locale) does not reach the next request; Swoole runs without coroutines | register every service that holds request state before it receives any; keep it out of statics and globals | `RequestSandboxTest::restoresEveryServiceBeforeReportingFailures`, `restoresStateMutatedDuringTheRequest`, `aServiceRegisteredDuringTheRequestIsRestoredAfterIt`, `SwooleDriverTest::aServiceRegisteredDuringARequestIsRestoredAfterIt`, `RequestCycleTest::aFailingErrorResponseStillRestoresAndEndsTheRequest` |
| V15.1.2 SBOM | 2 | `composer.lock` committed; `composer sbom` writes CycloneDX 1.5; `composer security` audits both locks (see Supply Chain) | keep the application's own inventory | CI, `composer sbom` |
| V15.2.2 resource-demanding functionality | 2 | FrankenPHP and RoadRunner workers recycle by request count and by memory, by default at 80 % of `memory_limit`, Swoole workers by request count only; garbage collection runs after each response | set request timeouts and process limits in the server | `WorkerConfigTest::defaultMemoryThresholdStaysBelowPhpMemoryLimit`, `FrankenPhpDriverTest::memoryThresholdRecyclesAndEmitsTheEvent` |
| V15.3.4 client address | 2 | `REMOTE_ADDR` comes from the server (the SAPI or Swoole's `remote_addr`); `X-Forwarded-For` stays an ordinary header | behind a proxy, resolve the client address with a trusted-proxy middleware, and have the proxy drop header names with an underscore: `X_Forwarded_For` is read as `X-Forwarded-For`, under Swoole too | `HttpMessageFactoryTest::aRequestHeaderNeverReplacesTheClientAddress` |
| V16.3.4 unexpected errors logged | 2 | a handler failure and a rejected request are logged with the exception under PSR-3's `exception` key; with an error handler, a handler failure is reported through it instead, once, under its correlation ID (ADR-009); when the logger or the error handler itself throws, PHP's error log names the first such failure of the worker by class and place, without its message | pass a PSR-3 logger or an error handler, because without either nothing is recorded; point it at a sink untrusted parties cannot read; watch PHP's error log, which says when records are lost | `requestFailedLogsTheExceptionUnderThePsr3Key`, `WorkerLifecycleTest::aLoggerThatThrowsReachesNeitherTheHooksNorTheCaller`, `anErrorHandlerThatThrowsDoesNotReachTheCaller`, `rejectedRequestLogsTheExceptionUnderThePsr3Key`, `WorkerLifecycleTest::withAnErrorHandlerAFailedRequestIsReportedThroughItInsteadOfLogged` |
| V16.5.1 generic error messages | 2 | a handler failure gets a fixed JSON 500 and a malformed RoadRunner payload a 400, without details; when a body stream fails before output has left PHP, that 500 carries neither the headers nor the content of the response that failed, except what is in a buffer that PHP does not let go: one that the application left open, or what `zlib.output_compression` has compressed, from 16 KiB on; rejected configuration values stay in typed properties of the exception | read what can fail in the handler: once output has left PHP, a body stream that fails cuts the response (README, Limits) | `CliServerTest::failureAnswersGeneric500WithoutDetails`, `aBodyThatFailsWhileItIsSentLeavesNothingInTheGeneric500`, `HttpMessageFactoryTest::nothingOfAResponseThatFailsWhileItIsSentReachesTheGeneric500`, `SwooleDriverTest::nothingOfAResponseWhoseBodyFailsReachesTheGeneric500`, `aHandlerFailureAnswersTheGeneric500AndTheNextRequestIsServed`, `RoadRunnerDriverTest::handlerFailureAnswersGeneric500WithoutLeakingTheException`, `malformedPayloadGets400AndServingContinues`, `HttpMessageFactoryTest::genericErrorResponsesDoNotCarryDetails`, `ExceptionTest::theRejectedValueIsTypedDataNotPartOfTheMessage` |
| V16.5.3 fail securely | 2 | no fallback driver; strict environment parsing; a restore failure is reported with its first cause (RT_9430) and the request still ends; a request whose state cannot be captured gets the 500 without reaching the handler; a logger, an error handler or a hook that throws keeps neither the 500 nor the next request from the client; stray output that the handler does not flush itself never changes the status or the headers, and every cookie is sent | bind Swoole to an internal address or put it behind a proxy | `RuntimeTest::unavailableExplicitDriverFailsInsteadOfFallingBack`, `aRestoreFailureKeepsTheServicesAndTheFirstCause`, `requestEndIsEmittedEvenWhenRestoreFails`, `aRequestWhoseStateCannotBeCapturedNeverReachesTheHandler`, `FrankenPhpDriverTest::aLoggerThatThrowsKeepsNeitherThe500NorTheNextRequestFromTheClient`, `CliServerTest::strayOutputDoesNotCorruptStatusOrHeaders`, `HttpMessageFactoryTest::emitPassesTheStatusToEveryHeaderAndKeepsEveryCookie` |
| V16.5.4 a last-resort handler | 3 | `run()` installs the error handler given to `useErrorHandler()`, or bound in the container, before the driver serves; each failed request is reported through it once and the worker goes on | give one: kariricode/error-handling implements the contract's port, and 2.3.0 is its first version for the Exception 3 this package requires | `RuntimeTest::theErrorHandlerReportsTheFailedRequestsOfTheSharedLifecycle`, `RuntimeFactoryTest::usesTheErrorHandlerBoundUnderTheContractsName`, `ErrorHandlerServerTest::aWarningBecomesAFailedRequestReportedUnderTheRequestId`, `aFailedRequestIsReportedOnceAndItsDetailsStayOutOfTheResponse` |

Headers come from PSR-7 messages, whose implementation (kariricode/http) rejects CR
and LF, and PHP's `header()` refuses a value with a new line; the runtime adds no
header encoding of its own. No secrets are committed: `kcode secret:scan` and its
self-test run in CI.

The tests that inject a fault or hostile input into one of these controls and
expect a refusal form the group `fail-closed` (Specification §24.2): run them
with `kcode test --group=fail-closed`, or with `composer security`.

## Supply Chain

- Runtime dependencies are interfaces and exception bases only:
  `psr/container`, `psr/http-message`, `psr/http-server-handler`,
  `psr/log`, `kariricode/contract` and `kariricode/exception`, which builds
  on the contract alone. The driver stacks (kariricode/http, spiral/roadrunner-http, spiral/roadrunner-worker,
  ext-swoole) are suggestions, installed by the application for the driver
  it runs.
- `composer.lock` is committed, resolved from Packagist with a clean
  Composer home, with no path repository.
- `composer security` validates the manifest and the lock, audits the
  runtime lock and the toolchain lock (`.kcode/composer.lock`) for
  advisories, and scans the tree for secrets.
- `composer sbom` writes a CycloneDX 1.5 document; CI keeps it as a build
  artifact.
- The toolchain is pinned in `devkit.php`; CI installs kcode with a verified
  checksum, pins every action by its full commit SHA and runs the
  dependency review on pull requests.
- Release tags are created and signed by the maintainer (Specification
  4.11.0 §32.2).

## Hardening checklist for applications

- Register every service that holds request state in `$runtime->sandbox`, when
  it is built and before it receives any.
- Keep request state out of static properties and globals.
- Point the PSR-3 logger, and the error handler's reporter, at a sink that
  untrusted parties cannot read.
- Keep `display_errors` off in production.
- Give the worker an error handler (`useErrorHandler()`, or bind one in the
  container) for a last-resort net that reports each failure once, under a
  correlation ID (ADR-009).
- Set request timeouts and process limits in the server.
- Bind Swoole to an internal address, or put it behind a proxy.
- Resolve client addresses behind proxies with a trusted-proxy middleware, and
  have the proxy drop header names with an underscore, as nginx does by default.

## References

- OWASP ASVS 5.0: https://owasp.org/www-project-application-security-verification-standard/
- PHP `header()`: https://www.php.net/manual/en/function.header.php
- CWE-209, Generation of Error Message Containing Sensitive Information: https://cwe.mitre.org/data/definitions/209.html
- PSR-3, Logger Interface §1.3: https://www.php-fig.org/psr/psr-3/
