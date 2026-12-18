# QD-V480-COMPLIANCE: kariricode/runtime

Quality record against KaririCode Specification 4.8.1 (§29.4), written from
measured runs: the CI run of `main` at `27e923125b06e5d9a536d7e51016b54b570fc4e6`
(2026-12-18), [run 50269931230](https://github.com/KaririCode-PHP/runtime/actions/runs/50269931230), on PHP 8.4.29 with
KaririCode Devkit 1.9.0 (`kcode.phar`, SHA-256
`a60e91f4e53086d371afae19967cfca9de83092665de304c2cfe7f8d24176d4b`) and the
tools locked in `devkit.lock`. The component version is 6.1.0, released from this revision.

**Status: PASS** — every §29.1 check that applies ran and passed.

**Standards:** Specification 4.8.1; ARFA 1.3 level 1; ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`).

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Code style | `composer cs-check` | 0 files to fix, @PER-CS3x0 | Found 0 of 76 files to fix | pass |
| Static analysis | `composer phpstan` | level max, 0 errors, no baseline | no errors | pass |
| Type coverage | `composer psalm` | error level 1, 0 errors, no baseline | no errors | pass |
| Complexity | `composer complexity` | §13 budgets | 123 methods within the §13 budgets of the Specification 4.8.0; 1 accepted breaches | pass |
| Algorithmic cost | `kcode perf:audit` | 0 findings outside the baseline | 33 file(s) in 30 ms, 0 finding(s), 0 accepted by the baseline | pass |
| Instruction counts | `composer perf-cachegrind` | every lane within 1% of the baseline (§13.4) | runtime-request 19,426,732 (opcache) and 17,198,466 (jit) instructions per steady pass, PHP 8.4.28, with `opcache.file_update_protection=0`; a pass serves 100 requests through `fromSwoole()`, a `RequestCycle` with four sandboxed services and two lifecycle hooks, and a JSON response (local run; ADR-011) | pass |
| Unit tests | `composer test` | every suite passes; failOn* set | 212 tests, 2610 assertions; `tools/test-http.sh` runs them again on the kariricode/http 6.0.1 commit it pins | pass |
| Mutation | `composer mutation` | MSI and covered MSI ≥ 80% | covered-code MSI 96%, mutation code coverage 100%, 15 escaped (the 15 of 5.0.0, an open item below) | pass |
| Security | `composer security` | no advisory; secret scan clean | no advisory, secret-scan: 0 finding(s) | pass |
| Specification | `kcode spec:check` | 0 failed | passed (7 passed, 1 warning(s), 0 failed, 0 incomplete) | pass |
| Examples (§17.3) | `kcode docs:examples:run` | 0 failed | 7 examples: 1 passed, 0 failed, 6 illustrative not run. | pass |

PHPStan and Psalm run without a baseline, and the `perf:audit` baseline is empty. Complexity accepts 1 legacy breach(es) of the §13 budgets, listed in `tools/complexity-baseline.json` (§13.2). `psalm.xml` declares issue handlers (see the file).

## Reproduction

CI repeats every row above on each push to `main` and on each pull request
([run 50269931230](https://github.com/KaririCode-PHP/runtime/actions/runs/50269931230)), except the instruction counts, which need Valgrind and the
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
