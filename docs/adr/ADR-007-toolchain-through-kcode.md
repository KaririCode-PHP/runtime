# ADR-007: Quality Gates through KaririCode Devkit, with the Root Configs

## Status

Accepted; amended 2026-12-02 (KaririCode Devkit 1.3.1) — V4.0.5

## Date

2026-11-28

## Context

The 4.0.5 review ran PHPUnit 11.5, PHPStan 2.x at level max (on `src` and
`tests`, without the strict or PHPUnit rules) and PHP-CS-Fixer with a house
ruleset over PSR-12, all from `require-dev`, and ignored `composer.lock`.
It had no Psalm, no mutation testing, no complexity gate, no secret scan
and no CI workflow.

KaririCode Specification V4.3.3 §29.1 names eight gates: tests, the
conformance suite, PHPStan at level max, Psalm at error level 1, PER Coding
Style, the §13 complexity budgets (cyclomatic ≤ 10, cognitive ≤ 15,
nesting ≤ 3, parameters ≤ 4), mutation testing with MSI ≥ 80, and
security. The ecosystem runs them through KaririCode Devkit: kcode 1.2.x
installs the versions pinned in `devkit.php` into `.kcode/`, with a lock of
its own, and runs the configs a component commits when `devkit.php` sets
`'root_configs' => true`.

### Prior Art

- KaririCode Devkit 1.2.2 (`kcode init`, `kcode test`, `kcode run`).
- kariricode/event-dispatcher ADR-009 and kariricode/i18n ADR-I18N-007: the
  same move, with the shared `tools/complexity.php`, `tools/sbom.php` and
  secret scan.

## Decision

| Item | Before | Now |
|---|---|---|
| Tools | `require-dev`: PHPUnit, PHPStan, PHP-CS-Fixer | `devkit.php`: PHPUnit 11.5.56, PHPStan 2.3.7 with phpstan-strict-rules 2.1.2, phpstan-phpunit 2.1.4 and tomasvotruba/cognitive-complexity 1.2.0, Psalm 6.19.1, PHP-CS-Fixer 3.95.27, Infection 0.35.5 |
| `require-dev` | the tools, the PSR-7 stacks, the RoadRunner packages and the Swoole IDE helper | the PSR-7 stacks, the RoadRunner packages and the Swoole IDE helper, which the driver tests and the analysers need; their lower bounds are the first releases without the implicit nullable parameters PHP 8.4 deprecates (nyholm/psr7 1.8.2, psr/http-factory 1.1.0, spiral/roadrunner-worker 3.6.1), so the suites run clean with the lowest dependencies |
| `composer.lock` | ignored | committed, resolved from Packagist with a clean Composer home; `export-ignore` |
| Style | PSR-12 with a house ruleset | PER Coding Style 3.0 (`@PER-CS3.0`), the version php-cs-fixer implements of the 3.1 the Spec pins (E-046), on `src`, `tests` and `tools` |
| PHPStan | level max on `src` and `tests` | the same, plus the strict, PHPUnit and cognitive rules; tests call PHPUnit's assertions statically |
| Psalm | none | error level 1 on `src`, no baseline, `#[\Override]` required; two suppressions, each scoped to one symbol (below) |
| Complexity | none | `kcode complexity` over `src`; one accepted breach (below) |
| Mutation testing | none | `composer mutation` through kcode: MSI ≥ 80 and covered MSI ≥ 80 (the Spec's floor) |
| `composer security` | none | `composer validate --strict`, the audit of the runtime lock and of `.kcode/composer.lock`, the secret scan and its self-test |
| CI | none | the gates on PHP 8.4 with pcov, kcode pinned by version and SHA-256; the suites on PHP 8.5 with the lowest versions the constraints allow; dependency review on pull requests |
| `extra` | `arfa` 1.3 level 1 with `error-codes` | `kariricode`: `arfa` 1.3 level 1, `asvs` 5.0 level 2, `spec` 4.3.3 (the error-code range follows the exception review); `branch-alias` `4.x-dev` |

The first measurement found 26 Psalm errors, one parameter breach of §13
and 19 files off PER-CS 3.0. The commit that records this decision fixes
them without changing behaviour:

- The 16 driver methods that implement `RuntimeDriver` carry
  `#[\Override]`.
- `HttpMessageFactory::fromSwoole()` maps header names to `$_SERVER` keys
  in a typed helper instead of copying mixed values in a loop;
  `SwooleDriver` narrows `rawContent()`, which returns `false` when Swoole
  cannot read the body, in a helper that takes `mixed`.
- `RequestCycle` divides the busy time by `served × 10⁶` in one step, and
  `WorkerConfig::defaultMemoryLimitMb()` returns 0 for an empty
  `memory_limit` before `ini_parse_quantity()` sees it.

Two Psalm reports are analyser limits, suppressed in `psalm.xml` for one
symbol each: Psalm's call map keeps the Swoole 4 signature of
`Swoole\Http\Response::header()`, whose value Swoole 4.6+ also accepts as a
list (the IDE helper of Swoole 6 declares `string|array`, and a list is the
only way to send several `Set-Cookie` headers); and Psalm 6 reports
`RequestCycle::$requestsServed`, a virtual property with a `get` hook and no
backing value, as not set in the constructor.

The parameter breach stays, listed with its reason in
`tools/complexity-baseline.json`: `HttpMessageFactory::fromSwoole()` takes
the seven inputs of Nyholm's `ServerRequestCreator::fromArrays()`, which it
forwards, as arrays read from `Swoole\Http\Request`, so the factory stays
testable without ext-swoole.

Amended 2026-12-02: the complexity check, the secret scan and the SBOM
run from KaririCode Devkit 1.3.1 (`kcode complexity`, `kcode secret:scan`,
`kcode sbom`), which ships them since 1.3.0. The copies in `tools/` are
gone, `tools/complexity-baseline.json` lists the accepted breaches, CI
pins kcode 1.3.1 by version and SHA-256, and the tool versions pinned in
`devkit.php` do not change.

## Consequences

### Positive

- The same gates, commands and versions as the other components; both
  locks are audited, and Psalm runs at level 1.
- Mutation testing measures the suites for the first time.

### Negative

- `composer install` alone does not bring the tools; contributors install
  kcode once (CONTRIBUTING.md).
- Two Psalm suppressions and one accepted breach, each tied to a symbol and
  a reason; they go when Psalm's call map or its property-hook support
  catches up, or when the Swoole factory changes shape.

## Alternatives Considered

| Alternative | Why not |
|---|---|
| Keep the tools in `require-dev` | their dependencies enter the component's lock and audit surface, and versions drift between components |
| Send Swoole headers one value at a time | Swoole replaces a header on each call, so only the last `Set-Cookie` would leave (the E27 regression) |
| Replace the virtual `$requestsServed` with a method | a public API change to satisfy one analyser; the hook is the idiom of PHP 8.4 the package already uses |
| A parameter object for `fromSwoole()` | its only caller is `SwooleDriver`, which would build it from the same seven arrays |

## References

- KaririCode Specification V4.3.3 §13, §19, §24, §25, §29, §31, §32; errata E-045, E-046.
- KaririCode Devkit 1.3.1: https://github.com/KaririCode-PHP/devkit/releases/tag/v1.3.1
- swoole/ide-helper 6: `Swoole\Http\Response::header(string $key, string|array $value, bool $format = true)`.
- kariricode/event-dispatcher ADR-009, kariricode/i18n ADR-I18N-007.
