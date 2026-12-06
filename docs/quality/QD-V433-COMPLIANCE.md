# QD-V433-COMPLIANCE: kariricode/runtime 4.0.5

- **Status: PASS** (automated gates)
- **Date:** 2026-11-28
- **Component:** kariricode/runtime 4.0.5; kariricode/contract ^2.11 (2.12.1 locked); kariricode/exception ^2.0.3 (2.0.3 locked); psr/container ^2.0; psr/http-message ^2.0; psr/http-server-handler ^1.0; psr/log ^3.0
- **Standards:** KaririCode Spec V4.3.3 §29 (gates) and §32 (supply chain); ARFA 1.3 level 1 (Structural); OWASP ASVS 5.0 level 2; PSR-7, PSR-15
- **Authors:** Walmir Silva <walmir.silva@kariricode.org>

Every automated gate of §29.1 passes, locally and in CI: run
[46111787311](https://github.com/KaririCode-PHP/runtime/actions/runs/46111787311)
passed the gates on PHP 8.4.28 and the suites on PHP 8.5.13 with the lowest
dependencies, at `7b7a84e`. The status turns FAIL if a gate fails. PASS
covers the automated gates (G1, G4, G5, G6); G3 needs a second reviewer
(§8). No score is assigned (E-006). This is the first quality record of the package; the
4.0.5 review of 2026-09-29 measured PHPUnit, PHPStan and PHP-CS-Fixer only
(SPEC-001 §14).

Toolchain amended 2026-12-02: the complexity check, the secret scan and
the SBOM run from KaririCode Devkit 1.3.1 (`kcode complexity`,
`kcode secret:scan` with its self-test, `kcode sbom`), and CI pins kcode
1.3.1 by version and SHA-256. The copies in `tools/` are gone; the tool
versions pinned in `devkit.php` do not change.

## 1. Gates (Spec V4.3.3 §29.1)

Measured locally on 2026-11-28 (§2). CI reported the same tests (182,
1,930 assertions) and the same mutants (457: 437 killed, 5 timed out, 15
escaped).

| Gate | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Tests | `composer test` | all pass, no warning, notice, deprecation or risky test | 182 tests: unit 149, integration 5 (PHP's built-in server), conformance 28 | pass |
| Conformance | `composer test-conformance` | all pass | 28 tests: `ArfaConformanceTest` (25 rules, §3), `CodeBlockRegistryTest` 3 | pass |
| PHPStan | `composer phpstan` | level max on `src` and `tests`, strict and PHPUnit rules, cognitive complexity ≤ 15 | 0 errors | pass |
| Psalm | `composer psalm` | level 1 on `src`, no baseline | 0 errors; 100 % of types inferred; two suppressions scoped to one symbol each (ADR-007) | pass |
| Coding standard | `composer cs-check` | PER-CS (E-045, E-046) | 0 of 63 files to fix | pass |
| Complexity | `composer complexity`, `composer phpstan` | cyclomatic ≤ 10, nesting ≤ 3, parameters ≤ 4 per method of `src`; cognitive ≤ 15 (§13) | 107 methods; 1 accepted parameter breach (ADR-007) | pass |
| Mutation | `composer mutation` | MSI ≥ 80 and covered-code MSI ≥ 80 (§19.4) | 457 mutants: 437 killed, 5 timed out, 15 escaped; MSI 96.72 %, covered-code MSI 96.72 %; mutation code coverage 100 % (§7) | pass |
| Security | `composer security` | valid manifest and lock, no advisory, no secret | manifest and lock valid; no advisories in the runtime lock or in `.kcode/composer.lock`; secret scan 0 findings (self-test ok) | pass |

Coverage with PCOV, suites `unit` and `integration`: lines 86.09 %
(396/460), methods 87.00 % (87/100), classes and enums 77.27 % (17/22).
The 64 lines left need what the CI image does not have: ext-swoole for
`SwooleDriver::serve()` and its server callbacks (54), a RoadRunner relay
for the worker `connect()` builds (2), the FrankenPHP SAPI without the
test polyfill (4), missing nyholm packages (2) and `Runtime::run()`, which
exits (2). The integration suite covers the emission path end to end
through PHP's built-in server, in a process of its own.

The suites also pass against the lowest versions the constraints allow, in
CI on PHP 8.5.13: kariricode/contract 2.11.0, kariricode/exception 2.0.3,
psr/container 2.0.0, psr/http-message 2.0, psr/http-server-handler 1.0.2
and psr/log 3.0.0, with the driver stacks at nyholm/psr7 1.8.2,
nyholm/psr7-server 1.1.0, spiral/roadrunner-http 3.5.2 and
spiral/roadrunner-worker 3.6.2.

`composer sbom` wrote a CycloneDX 1.5 document with 6 runtime components
(kariricode/contract 2.12.1, kariricode/exception 2.0.3, psr/container
2.0.2, psr/http-message 2.0, psr/http-server-handler 1.0.2, psr/log 3.0.2)
and 127 development components marked `excluded` (126 in CI).

## 2. Environment and Metadata

| Item | Value |
|---|---|
| Runtime | PHP 8.4.28 CLI, PCOV; no ext-swoole |
| Toolchain | KaririCode Devkit 1.2.2 with the root configs (ADR-007): PHPUnit 11.5.56, PHPStan 2.3.7 with phpstan-strict-rules 2.1.2 and phpstan-phpunit 2.1.4, Psalm 6.19.1, PHP-CS-Fixer 3.95.27, Infection 0.35.5, tomasvotruba/cognitive-complexity 1.2.0 |
| Lock | `composer.lock` resolved from Packagist with a clean Composer home; no path repository |
| `extra.kariricode` (gate G4, errata E-044) | `arfa` 1.3 level 1, `asvs` 5.0 level 2, `spec` 4.3.3, `error-code-range` RT 9400–9499 |
| Error codes | `RtCode`, 8 codes in 9400–9430, prefix RT; CODE-BLOCKS.md of the installed kariricode/exception 2.0.3, the lowest version allowed, lists the block as claimed (§8) |

## 3. Conformance Rules (§29.2)

`tests/Conformance/ArfaConformanceTest.php`; all 25 pass.

| Rule | Reference |
|---|---|
| Every source file is strict and declares exactly one named type | §25, PSR-4 |
| Docblocks meet the five comment criteria (C1 summary; Preconditions, Thread-safety, Side effects, Example, References) | §17 |
| Section markers are 72 columns wide (sources and tests) | §25 |
| Concrete classes are final | §5 |
| Value objects, the snapshot and the configuration are final readonly | §5.2 |
| Readonly classes declare no property hooks, nor `readonly` again inside | E-040 |
| Class constants are typed | §25 |
| Inheritance inside the package is at most two levels deep | §18 |
| No type keeps mutable static state | §5 |
| Names and methods avoid the forbidden patterns (Interface suffix, Manager/Helper/Util, toArray/fromArray/jsonSerialize, magic accessors) | §18, E-001 |
| Regular expressions anchor the end with `\z` | §24 |
| Call sites with three or more arguments name them (printf family and vendor APIs exempt) | §30, E-043 |
| Contracts are interfaces | §5, §31 |
| PSR-7 and PSR-15 types stay on the transport side (drivers, `HttpMessageFactory`, `RuntimeDriver`, `Runtime`) | ARFA 1.3 P4 |
| Enums are pure unless an external contract reads the value (`DriverType`, `WorkerEvent`, `RtCode`), with the justification written down | E-003 |
| Every directory is a namespace segment | PSR-4 |
| Public methods are not get/set accessors | §18 |
| Error codes are unique and inside the reserved block | §8 |
| Exceptions are built only by their named constructors | §8 |
| Every concrete exception belongs to exactly one contract family | §8.4 |
| `composer.json` declares the ARFA, ASVS and Spec versions; runtime dependencies are PHP, PSR interfaces, kariricode/contract and kariricode/exception | §29.3 G4, E-044, §31 |
| `composer.json` exposes the eight quality gates | §29.1 |
| Supply chain is pinned: lock committed, CI actions by commit SHA | §32 |
| Documentation follows the canonical layout: 8 ADRs with the seven sections, this record, SECURITY.md sections, CHANGELOG headings | §17, §31 |
| Documentation and sources cite Spec V4.3.3 | §17 C5 |

`CodeBlockRegistryTest` checks that `RtCode` is a valid code table, that
the installed CODE-BLOCKS.md lists 9400–9499 under RT for this package,
as claimed or released, and the documented sub-ranges.

## 4. Error Model (§8)

Every exception implements the marker `RuntimeException`, which declares
`$errorCode`, and extends the kariricode/exception base of exactly one
kariricode/contract family (ADR-008): Configuration
(`ConfigurationException`, 9400–9403, 9410, 9411), ContainerFailure
(`ContainerEntryException`, 9420) and Runtime (`SandboxException`, 9430).
`getCode()` is the `RtCode` number; messages start with `[RT_<code>]` and
quote identifiers; rejected values stay in `ConfigurationException::$subject`
(E-047). The 4.0.5 codes RT-9100 to RT-9130 moved by +300 out of
kariricode/i18n's block before the first release.

## 5. Security Controls (ASVS 5.0, level 2 declared)

| Control | Test |
|---------|------|
| Request state is restored after every request, failures included | `RequestSandboxTest`, `RequestCycleTest::testAFailingErrorResponseStillRestoresAndEndsTheRequest` |
| Handler failures answer a fixed 500 without details | `CliServerTest::testFailureAnswersGeneric500WithoutDetails`, `RoadRunnerDriverTest` |
| Stray output never corrupts the status or the headers | `HttpMessageFactoryTest`, `CliServerTest::testStrayOutputDoesNotCorruptStatusOrHeaders` |
| The status travels with every header; every cookie is sent | `HttpMessageFactoryTest::testEmitPassesTheStatusToEveryHeaderAndKeepsEveryCookie` |
| Rejected configuration values stay out of messages | `ExceptionTest::testTheRejectedValueIsTheSubjectNotPartOfTheMessage` |
| No silent fallback driver | `RuntimeTest::testUnavailableExplicitDriverFailsInsteadOfFallingBack` |
| No secrets committed | `kcode secret:scan` and its self-test |

SECURITY.md keeps the threat model, the residual risks and the supply-chain
controls.

## 6. Judgment Calls

| Topic | Decision | Reason |
|-------|----------|--------|
| Runtime dependencies | four PSR interface packages, kariricode/contract, kariricode/exception | interfaces and exception bases (§31); the driver stacks stay suggestions |
| Provider typing | `RuntimeServiceProvider` implements the DI ports of kariricode/contract | the framework and the runtime meet at the contract, neither depends on the other (ADR-004) |
| Psalm suppressions | Swoole's `Response::header()` and the virtual `RequestCycle::$requestsServed`, one symbol each | Psalm's call map keeps Swoole 4 signatures and Psalm 6 does not model virtual hooks (ADR-007) |
| Accepted complexity breach | `HttpMessageFactory::fromSwoole()` (seven parameters) | the inputs of nyholm's `ServerRequestCreator::fromArrays()`, which it forwards (ADR-007) |
| Lower bounds of the driver stacks (`require-dev`) | nyholm/psr7 1.8.2, psr/http-factory 1.1.0, spiral/roadrunner-worker 3.6.1 | earlier releases declare implicitly nullable parameters, which PHP 8.4 deprecates, and the suites fail on deprecations (ADR-007) |
| Named arguments on vendor APIs | positional for Swoole's server, `PSR7Worker` and `ServerRequestCreator` | OpenSwoole names parameters differently from Swoole; vendor names are not this package's contract (E-043) |
| Header emission tests | namespaced `header()`, `headers_sent()` and `http_response_code()` in `tests/Fixture/sapi_functions.php` | the CLI SAPI keeps no header list; the integration suite checks the real SAPI |
| Mutation target | MSI ≥ 80 and covered MSI ≥ 80 | the Spec's floor; first measurement of the package (§7) |
| PER-CS 3.1 | checked with `@PER-CS3.0` | PHP-CS-Fixer 3.95 implements 3.0 (E-046) |

## 7. Mutation Testing

| Measure | 2026-11-28, first run | 2026-11-28 |
|---------|-------|-------|
| Mutants | 439 | 457 |
| Detected (killed, timed out) | 359 | 442 |
| Escaped | 80 | 15 |
| MSI | 81.78 % | **96.72 %** (gate: 80 %) |

Infection mutates the lines the suites cover, hence the 100 % mutation
code coverage next to the 86.09 % line coverage of §1. The first run, with
the toolchain in place, already passed the gate; the tests of the
emission path, the drivers' loops, the lifecycle's records and the values
raised it. The 5 time-outs are mutants that make a worker loop endless;
Infection counts them as detected. The 15 escaped mutants:

| Mutants | Where | Why they survive |
|---|---|---|
| 6 | the nanosecond divisors of `RequestCycle::metrics()` and `WorkerLifecycle::uptimeSeconds()` off by one | a relative error of 10⁻⁹ or 10⁻⁶ that no timing test can measure |
| 4 | `SwooleDriver::isAvailable()` (3) and the Swoole arm of `Runtime`'s driver construction | they differ only where ext-swoole is loaded |
| 2 | `HttpMessageFactory::canCreateServerRequests()` and the PHP-FPM requirements text | they differ only without the nyholm packages, which every development install has |
| 1 | the request creator's `??=` | building it again on each call changes no behaviour |
| 2 | `WorkerConfig::defaultMemoryLimitMb()`: the empty-string guard and `<= 0` | `ini_parse_quantity('')` is 0, and 0 bytes give 0 MB either way |

§8 keeps the ext-swoole ones open: a CI job with ext-swoole would kill them
and cover `SwooleDriver::serve()`.

## 8. Open Items

| # | Item | Closes when |
|---|---|---|
| 1 | G3: independent review for P0 findings | a second reviewer signs off |
| 2 | Closed 2026-12-06: kariricode/exception 2.0.3 records RT 9400–9499 as claimed; `composer.json` requires ^2.0.3 and `CodeBlockRegistryTest` no longer accepts proposed | closed |
| 3 | `SwooleDriver::serve()` is not executed by any suite | a CI job with ext-swoole runs a Swoole integration test |
| 4 | 15 escaped mutants (§7) | each is killed by a test or stays documented as equivalent |
