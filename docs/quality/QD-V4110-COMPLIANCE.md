# QD-V4110-COMPLIANCE: kariricode/runtime

Quality record of version 6.3.0 against KaririCode Specification 4.11.0 (§29.4).
The gates ran on 2026-12-28 on revision [`e3dd3da16`](https://github.com/KaririCode-PHP/runtime/commit/e3dd3da1688214a12ec31d6e5826407263c4a886),
with PHP 8.4.29, the official KaririCode DevKit 1.15.0 (`kcode.phar`, SHA-256
`27d68088e0d467b7c1f2a3349dab10608198415d88ef086192c7b56169a1bc9a`) and the tools locked in `devkit.lock`.
The commits after it add these results and corrections of documents, and change nothing else.

- **Status: PASS** (G1, G4 and G5)

**Standards:** Specification 4.11.0; ARFA 1.3 level 1; ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`).

G6, the security gate of §24, runs on the exact commit of the release, so its result cannot be
in this file: the GitHub release carries its evidence.

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max, no error, no baseline | no error | pass |
| Code style | `composer cs-check` | no file to fix (`@PER-CS3x0`) | 0 of 83 files | pass |
| Complexity | `composer complexity` | budgets of §13, cognitive complexity included | 128 methods within the budgets, 1 accepted | pass |
| Algorithmic cost | `composer perf-audit` | no finding outside the baseline (§13.3) | 33 files, 0 findings, 0 accepted | pass |
| Instruction counts | `composer perf-cachegrind` | each lane within 1% of its baseline (§13.4) | runtime-request: 18,991,277 opcache (-3.44%), 15,750,185 jit (-8.87%) instructions per steady pass | pass |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 249 tests, 2,730 assertions | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 98.67% (521 of 528), domain 98.91% (362 of 366); branches: 96.60% (369 of 382), domain 98.43% (251 of 255), with the 12 PHP processes that the tests start; counted on a copy of `src/` in which the 22 unqualified calls of functions such as `substr()` have a leading backslash, because PHP 8.4 compiles each of them to two paths and the second one, a function of that name in the namespace, does not exist | pass |
| Mutation | `composer mutation` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 96%, 561 mutants, 17 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 39 tests, 2,162 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 51 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 8 checks passed, 0 warnings | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 33 run, 9 illustrative | pass |

Complexity accepts 1 legacy breach (§13.2), listed in `tools/complexity-baseline.json`:

- `HttpMessageFactory::fromSwoole` (parameters): Server, headers, cookies, query, parsed body, files and body: the seven inputs of the native request conversion. They arrive as arrays read from Swoole\Http\Request, so the factory stays testable without ext-swoole (ADR-007).

## Reproduction

[CI run 52425798710](https://github.com/KaririCode-PHP/runtime/actions/runs/52425798710) ran every check above except coverage and the instruction counts,
which CI does not repeat. Coverage ran on the same revision in a container without network, with PCOV for lines and Xdebug for branches, PHP 8.4.27: `kcode test --coverage`, and PHPUnit with `--path-coverage`.
The instruction counts ran in a container without network, with Valgrind 3.24.0 and PHP 8.4.28, the build of the baseline.

## Not automated

An independent reviewer decided these gates on 2026-12-28, on revision
`9a3cc49f53a64e08c3b7a14203b7013c1aaa12af`. The reviewer is an AI agent (Claude) that wrote
none of the changes, apart from the wording of the corrections it asked for. Another such agent had
reviewed the library in depth before.

| Gate | Decision | What it rests on |
|---|---|---|
| G2, the content: C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6) | Accepted | This review compared the README, SECURITY.md, SPEC-001, the decision records and the 6.3.0 section of the changelog with the code, and ran the 33 examples that can run. It had the texts name the new failure of `RequestSandbox::register()` as an exception to the compatibility promise, the versions that come with Exception 3 and how to update to them, and what stands in front of the JSON 500 when `zlib.output_compression` is on. |
| G3: a manual review for P0 issues | Accepted, no P0 | No critical defect is known at this commit. The state of the registered services agreed with an independent model in 40,000 random sequences with 133,137 requests, 1,044 simulated workers answered every request while the logger, a hook or the error handler threw, and over PHP's built-in web server the responses that did not fail were the same as in 6.2.0. |
| G4: the declared levels have evidence | Accepted | The eight rows of the ASVS 5.0 map and the threat model in SECURITY.md were checked against the code; every test they name exists and passes, and the rows that promised too much about recycling under Swoole, failures without a logger and output that is flushed or compressed were corrected. The conformance tests, which check the ARFA 1.3 level 1 rules and the declarations in composer.json, pass, and so do the 51 fail-closed tests. |

The decision covers the commits after that revision as well: they add 31 corrections of documents in the reviewer's own words and this record,
and change nothing else.

This review did not repeat static analysis or mutation testing, which run in CI. FrankenPHP, RoadRunner, Swoole and PHP-FPM were not started: stand-ins and PHP's built-in web server took their place. A response whose body fails after output has left PHP is cut, and under RoadRunner and Swoole an output buffer that a handler leaves open stays open for later requests; the README names both. A response that Swoole refuses to send is not recorded as a failure, because the driver does not read what `end()` returns.
