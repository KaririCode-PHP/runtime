# Security Policy — kariricode/runtime

Part of the KaririCode Framework. Security baseline: OWASP ASVS 5.0, target
level 2 (`extra.kariricode.asvs` in `composer.json`), KaririCode
Specification V4.3.3 §20–§24 and §32.

## Reporting a vulnerability

E-mail **walmir.silva@kariricode.org** with a description, the affected
version and a minimal reproduction. Do not open a public issue for
vulnerabilities. The fix timeline is agreed per report.

## Supported Versions

| Version | Status |
|---|---|
| 4.0.5 | Release pending (see `docs/quality/QD-V433-COMPLIANCE.md`) |
| < 4.0.5 | Not supported: never installable (SPEC-001 E44) |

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
| Request state reaching the next request (tenant, identity, locale) | `RequestSandbox` snapshots every registered `Sandboxable` before a request and restores all of them after it; a failed restore ends the worker (RT_9430); Swoole runs without coroutines, so requests in one process never interleave (ADR-002, ADR-006) | A service that is not registered, and static or global state in application code, keep what the last request left | V14 Data Protection, V15 Secure Coding and Architecture |
| Error details reaching clients | A handler failure is answered with a fixed JSON 500 and logged under PSR-3's `exception` key; a malformed RoadRunner payload gets a 400 | The logger's sink receives the details and must protect them; output the application already flushed cannot be recalled, so `emitServerError()` then sends nothing more | V16.5 Error Handling |
| Corrupted responses from stray output | `fromGlobals()` opens a buffer that `emit()` discards; the status travels with every `header()` call, so a `Location` header cannot turn a 202 into a 302 (E33) | Output the application flushes itself (`ob_flush()`, `flush()`) before `emit()` reaches the client | V15 Secure Coding and Architecture |
| Header injection and lost headers | Headers come from PSR-7 messages, whose implementation (nyholm/psr7) rejects CR and LF; PHP's `header()` refuses a value with a new line; Swoole receives each header's values as one list, so every `Set-Cookie` is sent (E27) | A PSR-7 implementation that skips validation still meets PHP's and Swoole's own refusal | V1 Encoding and Sanitization |
| Memory exhaustion in long-running workers | Recycling by request count and by memory, by default at 80 % of `memory_limit`; garbage collection after each response; `ignore_user_abort(true)` in FrankenPHP so aborted connections cannot wedge a worker (ADR-003, ADR-005) | One request can still reach `memory_limit`; request timeouts and process limits belong to the server (Caddy, the RoadRunner supervisor, `pm.max_requests`) | V15 Secure Coding and Architecture |
| Misconfiguration at boot | No fallback driver (RT_9401); strict environment parsing (RT_9402); worker settings and the listen address checked (RT_9410, RT_9411); rejected values kept in `$subject`, never in messages (E-047) | Swoole binds `0.0.0.0:8000` unless `KARIRICODE_LISTEN` says otherwise: keep it behind a proxy or bind an internal address | V13 Configuration |
| Spoofed client addresses | `REMOTE_ADDR` comes from the server (the SAPI, or Swoole's `remote_addr`); `X-Forwarded-For` stays an ordinary header | Applications behind a proxy must resolve the client address with a trusted-proxy middleware of their own | V4 API and Web Service |
| HTTP parsing | None by design: the server parses HTTP, and the runtime builds PSR-7 messages from what it receives | The server's parser is the attack surface; keep it updated | V4 API and Web Service |

## ASVS 5.0

Level 2 is the target. The controls above map to these requirements, each
with a test:

| Control | Test |
|---|---|
| Request state is restored after every request, failures included | `RequestSandboxTest::testRestoresEveryServiceBeforeReportingFailures`, `RequestCycleTest::testAFailingErrorResponseStillRestoresAndEndsTheRequest` |
| Handler failures answer a fixed 500 without details | `CliServerTest::testFailureAnswersGeneric500WithoutDetails`, `RoadRunnerDriverTest::testHandlerFailureAnswersGeneric500WithoutLeakingTheException`, `HttpMessageFactoryTest::testGenericErrorResponsesDoNotCarryDetails` |
| Malformed RoadRunner payloads answer 400 and serving continues | `RoadRunnerDriverTest::testMalformedPayloadGets400AndServingContinues` |
| Stray output never corrupts the status or the headers | `HttpMessageFactoryTest::testStrayOutputAfterFromGlobalsIsDiscardedByEmit`, `CliServerTest::testStrayOutputDoesNotCorruptStatusOrHeaders` |
| The status travels with every header; every cookie is sent | `HttpMessageFactoryTest::testEmitPassesTheStatusToEveryHeaderAndKeepsEveryCookie`, `CliServerTest::testAcceptedWithLocationKeepsItsStatus`, `CliServerTest::testEveryCookieIsEmitted` |
| Rejected configuration values stay out of messages | `ExceptionTest::testTheRejectedValueIsTheSubjectNotPartOfTheMessage` |
| No silent fallback driver | `RuntimeTest::testUnavailableExplicitDriverFailsInsteadOfFallingBack` |
| Workers recycle below `memory_limit` | `WorkerConfigTest::testDefaultMemoryThresholdStaysBelowPhpMemoryLimit`, `FrankenPhpDriverTest::testMemoryThresholdRecyclesAndEmitsTheEvent` |
| No secrets committed | `tools/secret-scan.php` and its self-test |

## Supply Chain

- Runtime dependencies are interfaces and exception bases only:
  `psr/container`, `psr/http-message`, `psr/http-server-handler`,
  `psr/log`, `kariricode/contract` and `kariricode/exception`, which builds
  on the contract alone. The driver stacks (nyholm/psr7,
  nyholm/psr7-server, spiral/roadrunner-http, spiral/roadrunner-worker,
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
- Release tags are created by the maintainer (Spec V4.3.3 §32).

## Hardening checklist for applications

- Register every service that holds request state in `$runtime->sandbox`.
- Keep request state out of static properties and globals.
- Point the PSR-3 logger at a sink that untrusted parties cannot read.
- Set request timeouts and process limits in the server.
- Bind Swoole to an internal address, or put it behind a proxy.
- Resolve client addresses behind proxies with a trusted-proxy middleware.

## References

- OWASP ASVS 5.0: https://owasp.org/www-project-application-security-verification-standard/
- PHP `header()`: https://www.php.net/manual/en/function.header.php
- CWE-209, Generation of Error Message Containing Sensitive Information: https://cwe.mitre.org/data/definitions/209.html
- PSR-3, Logger Interface §1.3: https://www.php-fig.org/psr/psr-3/
