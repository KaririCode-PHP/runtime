# QD-V480-COMPLIANCE: kariricode/runtime

Quality record against KaririCode Specification 4.8.1 (§29.4), written from
measured runs: the CI run of `main` at `f2fa8ab0cee18e727db77a38be081539823c41ed`
(2026-12-21), [run 50904595167](https://github.com/KaririCode-PHP/runtime/actions/runs/50904595167), on PHP 8.4.29 with
KaririCode Devkit 1.9.0 (`kcode.phar`, SHA-256
`a60e91f4e53086d371afae19967cfca9de83092665de304c2cfe7f8d24176d4b`) and the
tools locked in `devkit.lock`. The component version is 6.2.0; its release adds only documentation to that revision.

**Status: PASS** — every §29.1 check that applies ran and passed.

**Standards:** Specification 4.8.1; ARFA 1.3 level 1; ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`).

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Code style | `composer cs-check` | 0 files to fix, @PER-CS3x0 | Found 0 of 76 files to fix | pass |
| Static analysis | `composer phpstan` | level max, 0 errors, no baseline | no errors | pass |
| Type coverage | `composer psalm` | error level 1, 0 errors, no baseline | no errors | pass |
| Complexity | `composer complexity` | §13 budgets | 124 methods within the §13 budgets of the Specification 4.8.0; 1 accepted breaches | pass |
| Algorithmic cost | `kcode perf:audit` | 0 findings outside the baseline | 33 file(s) in 29 ms, 0 finding(s), 0 accepted by the baseline | pass |
| Instruction counts | `composer perf-cachegrind` | every lane within 1% of the baseline (§13.4) | runtime-request 20,433,693 (opcache) and 17,977,633 (jit) instructions per steady pass, −0.01% and −0.01% of v6.1.1. Both revisions were measured on one build of PHP 8.4.28, on which v6.1.1 itself counts 4.5 to 5.2% above the committed baseline, written on another build (local run; ADR-011) | pass |
| Unit tests | `composer test` | every suite passes; failOn* set | 214 tests, 2618 assertions; `tools/test-http.sh` runs them again on the kariricode/http commit it pins | pass |
| Mutation | `composer mutation` | MSI and covered MSI ≥ 80% | covered-code MSI 96%, mutation code coverage 100%, 15 escaped (the 15 of 5.0.0, an open item below) | pass |
| Security | `composer security` | no advisory; secret scan clean | no advisory, secret-scan: 0 finding(s) | pass |
| Specification | `kcode spec:check` | 0 failed | passed (7 passed, 1 warning(s), 0 failed, 0 incomplete) | pass |
| Examples (§17.3) | `kcode docs:examples:run` | 0 failed | 8 examples: 1 passed, 0 failed, 7 illustrative not run. | pass |

PHPStan and Psalm run without a baseline, and the `perf:audit` baseline is empty. Complexity accepts 1 legacy breach(es) of the §13 budgets, listed in `tools/complexity-baseline.json` (§13.2). `psalm.xml` declares issue handlers (see the file).

## Reproduction

CI repeats every row above on each push to `main` and on each pull request
([run 50904595167](https://github.com/KaririCode-PHP/runtime/actions/runs/50904595167)), except the instruction counts, which need Valgrind and the
PHP build of the baseline: `composer perf-cachegrind` repeats them locally
(ADR-011).

## Not automated

Open, not scored (E-006):

- G2: the content criteria C1–C5 of the documentation, beyond the examples
  that run.
- G3: a manual review for P0 issues.
- The coverage floors of §19.5: CI does not publish a coverage report.

## Open items

| Item | Owner |
|---|---|
| Signed tag for the release (§32.2) | author |
| Dependency review in CI needs the repository's dependency graph | author |
| The 15 mutants that escape, as in 5.0.0, in the drivers' availability checks, `HttpMessageFactory`, the uptime and latency arithmetic of `RequestCycle` and `WorkerLifecycle`, the match arms of `Runtime` that need a FrankenPHP, RoadRunner or FPM process, and the defaults of `WorkerConfig`: kill each with a test or record it as equivalent | maintainer |
