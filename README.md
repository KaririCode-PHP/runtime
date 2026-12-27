# KaririCode Runtime

[![CI](https://github.com/KaririCode-PHP/runtime/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/runtime/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/kariricode/runtime)](https://packagist.org/packages/kariricode/runtime)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%202-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.8.1-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.8.1)

Keeps a PSR-15 application booted between requests on FrankenPHP, RoadRunner or Swoole, or runs it on PHP-FPM.

## Contents

- [Overview](#overview)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Drivers and detection](#drivers-and-detection)
- [RequestSandbox — per-request state isolation](#requestsandbox--per-request-state-isolation)
- [Lifecycle hooks and observability](#lifecycle-hooks-and-observability)
- [Error handler](#error-handler)
- [Worker recycling](#worker-recycling)
- [Framework integration and custom drivers](#framework-integration-and-custom-drivers)
- [Environment variables](#environment-variables)
- [Limits](#limits)
- [Architecture](#architecture)
- [Ecosystem](#ecosystem)
- [Errors](#errors)
- [Upgrading from 5.x](#upgrading-from-5x)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Overview

Under PHP-FPM every request pays the full bootstrap: autoloading, container build, configuration, routes. Worker runtimes pay it once per worker and then serve many requests from the same process. What you gain is the bootstrap cost removed from each request, so it depends on how heavy your bootstrap is — measure it with your own application.

A persistent process brings two obligations this package handles for you:

- **State isolation** — `RequestSandbox` restores request-scoped state after every request.
- **Worker hygiene** — recycling by request count or memory, generic error responses, and PSR-3 logging of every failure.

## Requirements

- PHP ^8.4
- [kariricode/contract](https://github.com/KaririCode-PHP/contract) ^2.15
- [kariricode/exception](https://github.com/KaririCode-PHP/exception) ^2.0.3
- [psr/container](https://packagist.org/packages/psr/container) ^2.0
- [psr/http-message](https://packagist.org/packages/psr/http-message) ^2.0
- [psr/http-server-handler](https://packagist.org/packages/psr/http-server-handler)
  ^1.0
- [psr/log](https://packagist.org/packages/psr/log) ^3.0

## Installation

```bash
# FrankenPHP, Swoole or PHP-FPM
composer require kariricode/runtime kariricode/http

# RoadRunner
composer require kariricode/runtime kariricode/http "spiral/roadrunner-http:^3.6.1" spiral/roadrunner-worker

# Swoole also needs the extension (ext-openswoole 22+ works through its \Swoole namespace)
pecl install swoole
```

The package itself depends only on PSR interfaces, kariricode/contract and kariricode/exception; the driver stacks above are what the driver you run needs.

## Usage

```php
// illustrative — the front controller public/index.php of your application
<?php
// public/index.php
declare(strict_types=1);

use KaririCode\Runtime\Runtime;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = require dirname(__DIR__) . '/bootstrap/app.php'; // PSR-15 handler, booted once

$runtime = Runtime::boot();                              // detects the driver, reads KARIRICODE_*
$runtime->sandbox->register('tenant', $app->tenant());   // services with request state
$runtime->run($app);                                     // never returns
```

The same file serves every runtime. Server configuration examples (worker-mode Caddyfile, `.rr.yaml`) are in [SPEC-001 §10](docs/spec/SPEC-001-runtime-v4.md).

## Drivers and detection

| Driver | Selected when | Recycling |
|---|---|---|
| FrankenPHP | `frankenphp_handle_request()` exists **and** `FRANKENPHP_WORKER` is set (worker mode) | request count and memory, in the PHP loop |
| RoadRunner | `RR_MODE=http` | request count and memory, stop handshake |
| Swoole | only when selected: `KARIRICODE_RUNTIME_DRIVER=swoole` | native `max_request` |
| PHP-FPM | otherwise — also FrankenPHP classic mode, CGI, mod_php | php-fpm `pm.max_requests` |

There is no silent fallback: a detected or explicit driver whose requirements are missing fails at boot with **RT_9401** and a message naming what is missing. A RoadRunner worker started for another plugin (`RR_MODE=jobs`, `grpc`…) is rejected the same way. Swoole is never auto-detected because the extension is often loaded in FPM images.

## RequestSandbox — per-request state isolation

```php
use KaririCode\Runtime\Contract\Sandboxable;
use KaririCode\Runtime\Core\Sandbox\SandboxSnapshot;

final class TenantContext implements Sandboxable
{
    public private(set) ?string $tenantId = null;

    public function switchTo(string $tenantId): void
    {
        $this->tenantId = $tenantId;
    }

    public function snapshot(): SandboxSnapshot
    {
        return SandboxSnapshot::capture('tenant', ['tenantId' => $this->tenantId]);
    }

    public function restore(SandboxSnapshot $snapshot): void
    {
        $tenantId = $snapshot->state['tenantId'] ?? null;
        $this->tenantId = is_string($tenantId) ? $tenantId : null;
    }
}
```

Snapshot only request state (tenant, identity, locale), not caches or connection pools meant to persist. If any `restore()` fails, every other service is still restored and the worker ends with RT_9430. Requests in one process run strictly one at a time; under Swoole this is why coroutines are disabled ([ADR-006](docs/adr/ADR-006-swoole-sequential-mode.md)).

## Lifecycle hooks and observability

```php
// illustrative — $psr3Logger is your application's logger
use KaririCode\Runtime\Contract\WorkerLifecycleHook;
use KaririCode\Runtime\Enum\WorkerEvent;

$runtime = Runtime::boot(logger: $psr3Logger);
$runtime->addLifecycleHook(new class implements WorkerLifecycleHook {
    public function onWorkerEvent(WorkerEvent $event): void
    {
        // Started, RequestBegin, RequestFailed, RequestEnd, MemoryLimitExceeded, Stopping
    }
});
```

A handler exception is logged at `error` with the Throwable under the PSR-3 `exception` key and answered with `{"error":"Internal Server Error"}` — the client never sees details. `$runtime->metrics()` returns handled/failed counts, failure rate, uptime, peak memory and mean request duration for the worker.

## Error handler

Without an error handler, a failed request is logged through PSR-3 and answered with the generic 500, and PHP's own handlers stay in place. Give the worker the process-level net of [KaririCode Specification ADR-001](https://github.com/KaririCode-PHP/specification/blob/main/adr/ADR-001-protocol-agnostic-error-model.md) (decision 6), any implementation of kariricode/contract's `ErrorHandling\ErrorHandler` such as [kariricode/error-handling](https://github.com/KaririCode-PHP/error-handling) 1.1 or later, and `run()` installs it before serving: a PHP warning becomes an `ErrorException` the request bracket answers, a fatal error is the net's to report and answer, and each failed request is reported once, through the net, under its correlation ID ([ADR-009](docs/adr/ADR-009-the-error-handler.md)).

```php
// illustrative — needs kariricode/error-handling ^2.0, a PSR-3 logger and your kernel
use KaririCode\ErrorHandling\Core\Reporter\LoggerReporter;
use KaririCode\ErrorHandling\ErrorHandler;
use KaririCode\ErrorHandling\Incident;
use KaririCode\Runtime\Runtime;

$errors = new ErrorHandler(
    reporter: new LoggerReporter($logger),
    respond: static function (Incident $incident): void {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json');
        }

        echo json_encode(['error' => $incident->failure->message, 'correlation_id' => $incident->correlationId]);
    },
    correlate: static fn(): ?string => $_SERVER['HTTP_X_REQUEST_ID'] ?? null,
);

Runtime::boot()->useErrorHandler($errors)->run($kernel);
```

With a container, bind the handler under the contract's name and `RuntimeFactory` hands it to the runtime:

```php
// illustrative — any kariricode/contract BindableContainer
use KaririCode\Contract\ErrorHandling\ErrorHandler as ErrorHandlerContract;
use KaririCode\Runtime\Runtime;

$container->bind(ErrorHandlerContract::class, static fn(): ErrorHandlerContract => $errors, singleton: true);
$container->get(Runtime::class)->run($kernel);
```

kariricode/error-handling 1.2's `ErrorHandlingServiceProvider` makes that binding itself, reporting to the container's PSR-3 logger when one is bound; list it next to `RuntimeServiceProvider`.

- The respond closure answers what the net takes itself, an uncaught Throwable or a fatal error at shutdown; a failed request is answered by the request bracket, with the generic 500.
- The generic 500 does not carry the correlation ID; the report does.
- A malformed request and a failing lifecycle hook stay PSR-3 records.

## Worker recycling

After each response, the worker stops serving when it has served `KARIRICODE_MAX_REQUESTS` requests (failed ones included) or when real memory exceeds `KARIRICODE_MEMORY_LIMIT_MB` — by default 80% of PHP's `memory_limit`, so the recycle happens before PHP's own fatal error. Garbage collection also runs after each response, off the client's critical path. See [ADR-003](docs/adr/ADR-003-memory-based-recycling.md) and [ADR-005](docs/adr/ADR-005-worker-loop-ownership.md).

## Framework integration and custom drivers

```php
// illustrative — needs your PSR-11 container
use KaririCode\Runtime\Provider\RuntimeFactory;
use KaririCode\Runtime\Provider\RuntimeServiceProvider;

// Any PSR-11 container: the factory reuses the container's RequestSandbox
$runtime = (new RuntimeFactory())($container);

// Any BindableContainer of kariricode/contract, such as kariricode/dependency-injection's
(new RuntimeServiceProvider())->register($container);
```

Custom drivers are injected; there is no global registry:

```php
// illustrative — MyDriver is a driver of your own
$runtime = Runtime::boot(
    driverFactory: static fn(RequestSandbox $sandbox, WorkerLifecycle $lifecycle): RuntimeDriver
        => new MyDriver($sandbox, $lifecycle),
);
```

kariricode/framework 6.1 boots `RuntimeServiceProvider` without being told: the
package declares it under `extra.kariricode.providers` of its
composer.json, and `PackageManifest` reads it from the installed
packages. An application that needs another configuration passes its own
instance to `PackageManifest::providers()`, which takes the place of the
declared one.

## Environment variables

| Variable | Default | Applies to |
|---|---|---|
| `KARIRICODE_RUNTIME_DRIVER` | detected | all (`frankenphp`, `roadrunner`, `swoole`, `phpfpm`; case-insensitive) |
| `KARIRICODE_MAX_REQUESTS` | 500 | FrankenPHP, RoadRunner, Swoole (0 = never) |
| `KARIRICODE_MEMORY_LIMIT_MB` | 80% of `memory_limit` | FrankenPHP, RoadRunner (0 = disabled) |
| `KARIRICODE_WORKERS` | 4 | Swoole |
| `KARIRICODE_LISTEN` | `0.0.0.0:8000` | Swoole (`host:port`, `[ipv6]:port`) |
| `KARIRICODE_HTTP2` | true | Swoole |

The variables come from the process: `$_ENV`, then `$_SERVER`, then `getenv()`. An application that already has an `EnvironmentResolver` of kariricode/contract, such as those of kariricode/configurator or kariricode/dotenv, passes it, and the runtime reads the same source as every other package:

```php
// illustrative — $resolver is your application's EnvironmentResolver
use KaririCode\Runtime\Provider\RuntimeServiceProvider;

(new RuntimeServiceProvider($resolver))->register($container);
```

The markers of the process managers (`FRANKENPHP_WORKER`, `RR_MODE`) stay in the process environment, where each driver checks that it can run. Detection asks the resolver for them: one that does not see the process needs `KARIRICODE_RUNTIME_DRIVER`.

Malformed values fail at boot (RT_9402) instead of silently becoming defaults. Worker counts and request timeouts for FrankenPHP, RoadRunner and PHP-FPM belong to the server configuration.

## Limits

- One request at a time per worker process: coroutine concurrency inside a process is not supported, and Swoole runs with coroutines off; concurrency comes from worker processes ([ADR-002](docs/adr/ADR-002-request-sandbox.md), [ADR-006](docs/adr/ADR-006-swoole-sequential-mode.md)).
- Swoole is never detected: it runs only with `KARIRICODE_RUNTIME_DRIVER=swoole` ([ADR-001](docs/adr/ADR-001-driver-abstraction.md)).
- Workers recycle by memory threshold; state a service keeps outside the request sandbox survives between requests until the worker recycles ([ADR-002](docs/adr/ADR-002-request-sandbox.md), [ADR-003](docs/adr/ADR-003-memory-based-recycling.md)).
- The process-level net is opt-in: without an error handler, a PHP warning in a request stays a warning and a fatal error is left to PHP. With one, the generic 500 still carries no correlation ID; the report does ([ADR-009](docs/adr/ADR-009-the-error-handler.md)).

## Architecture

```
src/
├── Runtime.php            composition root: boot, run, metrics
├── Configuration/         Environment (strict env parsing)
├── Contract/              RuntimeDriver, Sandboxable, WorkerLifecycleHook
├── Core/
│   ├── Driver/            FrankenPhp, RoadRunner, Swoole, PhpFpm (transport only)
│   ├── Http/              HttpMessageFactory (PSR-7 conversion, SAPI emitter)
│   ├── Lifecycle/         RequestCycle (shared request bracket), WorkerLifecycle
│   └── Sandbox/           RequestSandbox, SandboxSnapshot
├── Enum/                  DriverType, WorkerEvent, RecycleReason
├── Exception/             RtCode, RuntimeException (marker), Configuration-, ContainerEntry-, SandboxException
├── Provider/              RuntimeFactory (PSR-11), RuntimeServiceProvider
└── ValueObject/           WorkerConfig, ListenAddress, RuntimeResult
```

## Ecosystem

```
application (PSR-15 handler)
        │
kariricode/runtime ── PSR-7 / PSR-15 boundary (kariricode/http), PSR-3 logging, PSR-11 factory
        │
FrankenPHP · RoadRunner · Swoole · PHP-FPM
```

Other components integrate through contracts, not code dependencies: stateful registries (e.g. tenancy) implement `Sandboxable`; the framework registers the runtime through `RuntimeServiceProvider` ([ADR-004](docs/adr/ADR-004-framework-integration-boundary.md)); kariricode/error-handling 1.1 or later, or any implementation of kariricode/contract's `ErrorHandling\ErrorHandler`, is the process-level net the runtime installs ([ADR-009](docs/adr/ADR-009-the-error-handler.md)). The runtime depends only on PSR packages, kariricode/contract and kariricode/exception.

## Errors

Every exception implements `KaririCode\Runtime\Exception\RuntimeException`, carries an `RtCode` case in `$errorCode` (block 9400–9499 of the ecosystem registry) and extends the kariricode/exception base of one family ([ADR-008](docs/adr/ADR-008-exceptions-on-the-family-bases.md)). Each code has its own final class, built only by its named constructors, one per rule ([ADR-010](docs/adr/ADR-010-one-class-per-failure.md)); `ConfigurationException` is the interface of 9400–9411. Messages start with `[RT_<code>]`; a rejected value stays out of the message, in a typed property of its class.

| Code | Exception | Named constructors | Data | Meaning |
|---|---|---|---|---|
| RT_9400 | `UnknownDriverException` | `fromEnvironment()` | `$value` | `KARIRICODE_RUNTIME_DRIVER` names no driver |
| RT_9401 | `DriverUnavailableException` | `frankenPhpWorker()`, `frankenPhpSapi()`, `roadRunnerHttp()`, `roadRunnerNotHttp()`, `swoole()`, `phpFpm()` | `$driver` | driver requirements not met (SAPI marker, extension or package) |
| RT_9402 | `InvalidEnvironmentValueException` | `notAnInteger()`, `notABoolean()` | `$name`, `$value` | malformed runtime environment variable |
| RT_9403 | `MissingDependencyException` | `httpMessages()` | `$package` | kariricode/http missing |
| RT_9410 | `InvalidWorkerSettingException` | `belowOne()`, `negative()` | `$setting`, `$value` | worker setting out of range |
| RT_9411 | `InvalidListenAddressException` | `unterminatedIpv6()`, `textAfterIpv6()`, `missingHost()`, `portOutOfRange()` | `$listen` | malformed listen address |
| RT_9420 | `ContainerEntryException` | `unexpectedType()` | `$id`, `$type` | a container entry `RuntimeFactory` reads has the wrong type |
| RT_9430 | `SandboxException` | `restoreFailed()` | `$serviceIds` | request state could not be restored; the worker ends |

## Upgrading from 5.x

6.0.0 gives each failure its own final class (ADR-010). The codes and the families keep their values.

| 5.x | 6.0 |
|---|---|
| `ConfigurationException::unknownDriver($value)` | `UnknownDriverException::fromEnvironment($value)` |
| `ConfigurationException::driverUnavailable($driver, $requirement)` | `DriverUnavailableException::frankenPhpWorker()`, `frankenPhpSapi()`, `roadRunnerHttp()`, `roadRunnerNotHttp()`, `swoole()`, `phpFpm()` |
| `ConfigurationException::invalidEnvironmentValue($name, $value, $expected)` | `InvalidEnvironmentValueException::notAnInteger($name, $value)`, `notABoolean($name, $value)` |
| `ConfigurationException::missingDependency($package, $purpose)` | `MissingDependencyException::httpMessages()` |
| `ConfigurationException::invalidWorkerSetting($setting, $expected, $value)` | `InvalidWorkerSettingException::belowOne($setting, $value)`, `negative($setting, $value)` |
| `ConfigurationException::invalidListenAddress($reason, $listen)` | `InvalidListenAddressException::unterminatedIpv6($listen)`, `textAfterIpv6($listen)`, `missingHost($listen)`, `portOutOfRange($listen)` |

- `ConfigurationException` is an interface now, so a `catch` of it keeps working.
- `$subject` is gone: read `$value`, `$listen`, `$setting` or `$name` on the class.
- The message of `ContainerEntryException` quotes the container entry; `$id` and `$type` hold the entry and what it resolved to.
- Messages end with a full stop.

## Conformance

This revision declares KaririCode Specification 4.8.1, ARFA 1.3 level 1 and ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`). Its quality record, measured on the CI run of the revision, is [QD-V480-COMPLIANCE](docs/quality/QD-V480-COMPLIANCE.md); the records of earlier versions stay in [docs/quality](docs/quality).

| Standard | Declared in `composer.json` |
|---|---|
| KaririCode Specification | 4.8.1 |
| ARFA | 1.3, level 1 |
| OWASP ASVS | 5.0, level 2 |
| Error codes | RT 9400–9499 |

The ASVS 5.0 requirements, one by one, with the tests behind them:
[SECURITY.md](SECURITY.md#asvs-50-requirement-map).

## Compatibility

The 33 public types tagged `@api` are covered: within 6.x, a release does not remove or rename a type, a public method, a public property, a constant or an enum case, and does not change a signature in a way that breaks a caller (KaririCode Specification 4.8 §32.3). Message texts, performance and cache or serialized formats are not part of the promise.

## Development

The gates run through [admitted KaririCode DevKit 1.14.0](https://github.com/KaririCode-PHP/devkit/releases/tag/v1.14.0)
with the configs committed here ([ADR-007](docs/adr/ADR-007-toolchain-through-kcode.md)).
Verify the signed tag, release provenance, SHA-256 and attestation before
installation. It embeds Specification 4.10.1 and the first-party E-099
cognitive rule at the same limit; the historic component declaration remains
unchanged pending independent admission:

```bash
composer install && kcode init   # the runtime, then the toolchain pinned in devkit.php
composer check                   # style, PHPStan max, Psalm 1, complexity, the three suites, mutation
composer test                    # unit, integration (PHP's built-in server) and conformance suites
composer mutation                # Infection: MSI ≥ 80
composer security                # validate, audit of both locks, secret scan
composer sbom                    # CycloneDX 1.5
composer perf-cachegrind         # the instruction lane of §13.4, under Valgrind (ADR-011)
```

The measured results and open items are in [QD-V480-COMPLIANCE](docs/quality/QD-V480-COMPLIANCE.md), and the judgment calls of 4.0 in [QD-V433-COMPLIANCE](docs/quality/QD-V433-COMPLIANCE.md); the threat model in [SECURITY.md](SECURITY.md); how to contribute in [CONTRIBUTING.md](CONTRIBUTING.md). Design decisions: [ADR-001](docs/adr/ADR-001-driver-abstraction.md) to [ADR-011](docs/adr/ADR-011-the-request-lane.md). Full specification and errata: [SPEC-001](docs/spec/SPEC-001-runtime-v4.md). Changes: [CHANGELOG](CHANGELOG.md).

## Documentation

- [SPEC-001 — KaririCode\Runtime](docs/spec/SPEC-001-runtime-v4.md)
- [Architecture decision records](docs/adr) (11)
- [QD-V480-COMPLIANCE: kariricode/runtime](docs/quality/QD-V480-COMPLIANCE.md)
- [QD-V460-COMPLIANCE: kariricode/runtime](docs/quality/QD-V460-COMPLIANCE.md)
- [QD-V433-COMPLIANCE: kariricode/runtime 4.0.5](docs/quality/QD-V433-COMPLIANCE.md)

## Security

Report a vulnerability privately, as [SECURITY.md](SECURITY.md) describes;
please do not open a public issue.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for the setup and the code rules.
Questions and bug reports go to
[GitHub issues](https://github.com/KaririCode-PHP/runtime/issues); pull requests
must pass `composer check`.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

[MIT](https://github.com/KaririCode-PHP/devkit/blob/main/LICENSE) © Walmir Silva / KaririCode Framework
