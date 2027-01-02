# QD-V4110-COMPLIANCE: kariricode/runtime

Quality record of version 6.4.0 against KaririCode Specification 4.11.0 (§29.4).
The gates ran on 2027-01-02 on revision [`c1b1f4dc9`](https://github.com/KaririCode-PHP/runtime/commit/c1b1f4dc99ee5b02a8f8794537076ae03f53e80b),
with PHP 8.4.29, the official KaririCode DevKit 1.15.0 (`kcode.phar`, SHA-256
`27d68088e0d467b7c1f2a3349dab10608198415d88ef086192c7b56169a1bc9a`) and the tools locked in `devkit.lock`.
The commit after it changes documents only: it adds the version, its date and these results.

- **Status: PASS** (G1, G4 and G5)

**Standards:** Specification 4.11.0; ARFA 1.3 level 1; ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`).

G6, the security gate of §24, runs on the exact commit of the release, so its result cannot be
in this file: the GitHub release carries its evidence.

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max, no error, no baseline | no error | pass |
| Code style | `composer cs-check` | no file to fix (`@PER-CS3x0`) | 0 of 84 files | pass |
| Complexity | `composer complexity` | budgets of §13, cognitive complexity included | 132 methods within the budgets, 1 accepted | pass |
| Algorithmic cost | `composer perf-audit` | no finding outside the baseline (§13.3) | 34 files, 0 findings, 0 accepted | pass |
| Instruction counts | `composer perf-cachegrind` | each lane within 1% of its baseline (§13.4) | runtime-request: 18,990,846 opcache (+0.00%), 15,750,745 jit (+0.00%) instructions per steady pass; the change is against 6.3.0, counted on the same machine | pass |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 254 tests, 2,846 assertions | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 98.50% (527 of 535), domain 98.39% (306 of 311); branches: 91.57% (413 of 451), domain 93.94% (217 of 231) | pass |
| Mutation | `composer mutation` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 96%, 577 mutants, 18 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 39 tests, 2,265 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 54 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 8 checks passed, 0 warnings | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 34 run, 9 illustrative | pass |

Complexity accepts 1 legacy breach (§13.2), listed in `tools/complexity-baseline.json`:

- `HttpMessageFactory::fromSwoole` (parameters): Server, headers, cookies, query, parsed body, files and body: the seven inputs of the native request conversion. They arrive as arrays read from Swoole\Http\Request, so the factory stays testable without ext-swoole (ADR-007).

## Reproduction

[CI run 53289987643](https://github.com/KaririCode-PHP/runtime/actions/runs/53289987643) ran every check above except coverage and the instruction counts,
which CI does not repeat. Another job ran the same 254 tests with PHP 8.5.14 and the lowest dependencies, and all pass.

Coverage ran on the same revision with PHP 8.4.29: PCOV for the lines and Xdebug 3.4.5 for the branches. The domain is `src/Core`.
The build of Xdebug leaves out the paths, which this count does not use, and has one correction, a bounds check for generators
that resume. The count is of `src/` as it is: PHP 8.4 compiles an unqualified call such as `substr()` to two branches, and the
second, a function of that name in the namespace, does not exist.
The instruction counts of 6.3.0 and of this revision ran on one machine, in containers without network, with PHP 8.4.29 and the
Valgrind of Debian.

## Not automated

Two gates wait for a reviewer, and are **open** for 6.4.0:

- **G2, the content:** C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6).
- **G3:** a manual review for P0 issues.

The corrections since 6.3.0 were written or integrated by an AI agent (Claude), which does not review its own work. G4 is met:
`composer.json` declares both levels, and the conformance tests check it. The review of 6.3.0 is in
[its record](https://github.com/KaririCode-PHP/runtime/blob/v6.3.0/docs/quality/QD-V4110-COMPLIANCE.md); it does not cover what changed since.
