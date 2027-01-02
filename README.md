# KaririCode Runtime

[![CI](https://github.com/KaririCode-PHP/runtime/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/runtime/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/kariricode/runtime)](https://packagist.org/packages/kariricode/runtime)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%202-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.11.0-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.11.0)

Keeps a PSR-15 application booted between requests on FrankenPHP, RoadRunner or Swoole, or runs it on PHP-FPM.

Under PHP-FPM the application is built again for every request: autoloading,
container, configuration, routes. A worker server builds it once and keeps it in
memory, which brings two new problems: what one request leaves behind can reach
the next, and memory grows. This library runs one PSR-15 handler under both
models from the same front controller, puts registered state back after each
request and replaces a worker after a number of requests or above a memory
threshold. Use it to keep an API or a site booted between requests, to move an
existing PSR-15 application from PHP-FPM to a worker server without a second
entry point, or to serve many tenants from one worker without mixing them.

It works with any PSR-15 handler, without a framework. Each driver needs its
server (FrankenPHP, RoadRunner, the Swoole extension or a PHP SAPI) and
`kariricode/http`, which builds the PSR-7 messages.

## Contents

- [Overview](#overview)
- [Features](#features)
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

`Runtime::boot()` finds out which server started the process and prepares the
matching driver. `run()` then serves requests until the server or a recycling
rule ends the worker. Every driver uses the same steps: capture the registered
state, call your handler, send the response, record a failure if there was one,
restore the state. What you gain is the bootstrap time removed from each request,
so it depends on how heavy your bootstrap is: measure it with your own
application.

| You want to | Use | See |
|---|---|---|
| run one front controller on PHP-FPM and on a worker server | `Runtime::boot()->run($handler)` | [Usage](#usage) |
| choose between FrankenPHP, RoadRunner and Swoole | the driver table | [Drivers and detection](#drivers-and-detection) |
| keep the tenant, user or locale of one request out of the next | `RequestSandbox` | [Request state](#requestsandbox--per-request-state-isolation) |
| replace a worker before a slow leak fills its memory | request and memory limits | [Worker recycling](#worker-recycling) |
| log failures, count requests or react when a worker stops | a PSR-3 logger, `metrics()` and lifecycle hooks | [Lifecycle hooks and observability](#lifecycle-hooks-and-observability) |
| report warnings and fatal errors too, with a correlation ID | an error handler | [Error handler](#error-handler) |
| run on a server that is not in the list | a driver of your own | [Framework integration and custom drivers](#framework-integration-and-custom-drivers) |

**Boundaries.** The application says which services hold request state; statics,
globals and services it does not register keep what a request left in them. The
server owns the number of processes (except under Swoole), request timeouts, TLS
and static files. The runtime serves HTTP requests only: background jobs belong
to a queue such as [`kariricode/queue`](https://github.com/KaririCode-PHP/queue),
and routing and middleware to the handler, for example with
[`kariricode/http`](https://github.com/KaririCode-PHP/http).

## Features

- **Four drivers.** FrankenPHP worker mode, RoadRunner's http plugin, Swoole (or
  OpenSwoole 22+), and one request per execution on PHP-FPM, CGI, mod_php or
  FrankenPHP classic mode. [Drivers and detection](#drivers-and-detection)
- **Detection without a silent fallback.** The driver is detected, or named in
  `KARIRICODE_RUNTIME_DRIVER`. Swoole must be named. A driver whose requirements
  are missing stops the boot and says what is missing.
  [Drivers and detection](#drivers-and-detection)
- **Request state.** Services that implement `Sandboxable` and that you register in
  the sandbox are captured before a request, or when you register them during one,
  and restored after it, also when the request failed. A worker that cannot
  restore a service ends.
  [Request state](#requestsandbox--per-request-state-isolation)
- **Recycling.** By number of requests under the three worker servers, and by
  memory under FrankenPHP and RoadRunner. [Worker recycling](#worker-recycling)
- **Failed requests.** The client receives a fixed JSON 500 without details, and
  the exception goes to your PSR-3 logger. RoadRunner requests that cannot be
  decoded receive a 400.
  [Lifecycle hooks and observability](#lifecycle-hooks-and-observability)
- **Lifecycle events.** Six events, from the start of the worker to its stop, for
  your own hooks. A hook that fails is logged and does not stop the request.
  [Lifecycle hooks and observability](#lifecycle-hooks-and-observability)
- **Worker metrics.** Requests handled and failed, failure rate, uptime, peak
  memory and mean duration, for the current worker.
  [Lifecycle hooks and observability](#lifecycle-hooks-and-observability)
- **Error handler.** Optional: any implementation of the `ErrorHandler` interface
  of `kariricode/contract` also covers PHP warnings and fatal errors.
  [Error handler](#error-handler)
- **Settings.** Environment variables read strictly, a `WorkerConfig` object, or
  the `EnvironmentResolver` your application already uses.
  [Environment variables](#environment-variables)
- **Containers.** A factory for any PSR-11 container and a service provider for
  the containers of `kariricode/contract`; `kariricode/framework` registers it
  by itself. [Framework integration](#framework-integration-and-custom-drivers)
- **Your own driver.** An interface, the shared request steps and the PSR-7
  conversion, for a server the package does not cover.
  [Custom drivers](#framework-integration-and-custom-drivers)

## Requirements

- PHP ^8.4
- [kariricode/contract](https://github.com/KaririCode-PHP/contract) ^2.15
- [kariricode/exception](https://github.com/KaririCode-PHP/exception) ^3.0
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

Save this as `index.php` beside `composer.json` and run `php index.php`: it
prints `Hello from KaririCode Runtime`. No worker server is there to detect, so the
driver for one request per execution serves it.

```php
<?php

declare(strict_types=1);

require 'vendor/autoload.php';

use KaririCode\Http\Core\Factory\HttpFactory;
use KaririCode\Runtime\Runtime;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

$app = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $response = new HttpFactory()->createResponse(200);
        $response->getBody()->write("Hello from KaririCode Runtime\n");

        return $response;
    }
};

$runtime = Runtime::boot();                 // detects the driver, reads KARIRICODE_*
register_shutdown_function(static function () use ($runtime): void {
    assert($runtime->metrics()->requestsHandled === 1);
});
$runtime->run($app);                        // serves, then ends the process
```

`php -S localhost:8000 index.php` serves the same file over HTTP.

### Front controller of an application

```php
// illustrative — public/index.php of your application, with its bootstrap file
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

Register each service when it is built, before it holds request state. A service registered before `run()` is captured before every request; one that your container builds during a request is captured when you register it, and restored after that request too ([ADR-012](docs/adr/ADR-012-services-registered-during-a-request.md)). What a service held before it was registered is taken as clean. Snapshot only request state (tenant, identity, locale), not caches or connection pools meant to persist. If any `restore()` fails, every other service is still restored and the worker ends with RT_9430. Requests in one process run strictly one at a time; under Swoole this is why coroutines are disabled ([ADR-006](docs/adr/ADR-006-swoole-sequential-mode.md)).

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

A handler exception is logged at `error` with the Throwable under the PSR-3 `exception` key and answered with `{"error":"Internal Server Error"}` — the client never sees details. When the logger or the error handler itself throws, the request is still answered and the worker goes on, but that record is lost: PHP's error log names the first such failure of the worker (under PHP-FPM, of the request) by class, file and line, so watch that log too. `$runtime->metrics()` returns handled/failed counts, failure rate, uptime, peak memory and mean request duration for the worker.

## Error handler

Without an error handler, a failed request is logged through PSR-3 and answered with the generic 500, and PHP's own handlers stay in place. Give the worker the process-level net of [KaririCode Specification ADR-001](https://github.com/KaririCode-PHP/specification/blob/main/adr/ADR-001-protocol-agnostic-error-model.md) (decision 6), any implementation of kariricode/contract's `ErrorHandling\ErrorHandler` such as [kariricode/error-handling](https://github.com/KaririCode-PHP/error-handling) 2.3 or later, and `run()` installs it before serving: a PHP warning becomes an `ErrorException` the request bracket answers, a fatal error is the net's to report and answer, and each failed request is reported once, through the net, under its correlation ID ([ADR-009](docs/adr/ADR-009-the-error-handler.md)).

```php
// illustrative — needs kariricode/error-handling ^2.3, a PSR-3 logger and your kernel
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

The `ErrorHandlingServiceProvider` of kariricode/error-handling makes that binding itself, reporting to the container's PSR-3 logger when one is bound; list it next to `RuntimeServiceProvider`.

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

- Failures are recorded only when you pass a PSR-3 logger or an error handler: without either, a failed request answers 500 and leaves no trace ([Lifecycle hooks and observability](#lifecycle-hooks-and-observability)).
- The unit tests simulate FrankenPHP, RoadRunner and Swoole, and the integration tests drive PHP's built-in server: try your own server configuration before production ([CONTRIBUTING.md](CONTRIBUTING.md)).
- Under PHP-FPM and FrankenPHP a response body is sent in chunks. When its stream fails after output has left PHP (with `output_buffering` off, after the first chunk), the response is cut and the client does not get the JSON 500: read what can fail in the handler, before you return the response. With `zlib.output_compression` on, PHP keeps what it has compressed: when the stream fails after 16 KiB, the JSON 500 stands after that part of the body, so let the web server compress ([SPEC-001 §9](docs/spec/SPEC-001-runtime-v4.md)).
- Swoole workers recycle by request count only; `KARIRICODE_MEMORY_LIMIT_MB` has no effect there. Each response body is read into memory before it is sent ([SPEC-001 §4](docs/spec/SPEC-001-runtime-v4.md)).
- Swoole listens on `0.0.0.0:8000`, every network interface, unless `KARIRICODE_LISTEN` says otherwise ([SECURITY.md](SECURITY.md)).
- Under PHP-FPM and Swoole, header names that differ only in `-` and `_` become one header: have the proxy in front, also one in front of FrankenPHP, drop names with an underscore, as nginx does by default ([SECURITY.md](SECURITY.md)).
- Memory is checked after a response, so one request can still reach PHP's `memory_limit`. Request timeouts belong to the server ([ADR-003](docs/adr/ADR-003-memory-based-recycling.md)).
- One request at a time per worker process: coroutine concurrency inside a process is not supported, and Swoole runs with coroutines off; concurrency comes from worker processes ([ADR-002](docs/adr/ADR-002-request-sandbox.md), [ADR-006](docs/adr/ADR-006-swoole-sequential-mode.md)).
- Swoole is never detected: it runs only with `KARIRICODE_RUNTIME_DRIVER=swoole` ([ADR-001](docs/adr/ADR-001-driver-abstraction.md)).
- State kept outside the request sandbox (a service that is not registered, a static property, a global, and under RoadRunner and Swoole an output buffer that a handler leaves open) survives between requests until the worker recycles ([ADR-002](docs/adr/ADR-002-request-sandbox.md), [ADR-003](docs/adr/ADR-003-memory-based-recycling.md)).
- What a service held before it was registered is taken as clean: a service registered after it received the tenant of a request starts every later request with that tenant ([ADR-012](docs/adr/ADR-012-services-registered-during-a-request.md)).
- The process-level net is opt-in: without an error handler, a PHP warning in a request stays a warning and a fatal error is left to PHP. With one, the generic 500 still carries no correlation ID; the report does ([ADR-009](docs/adr/ADR-009-the-error-handler.md)).

## Architecture

```text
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

```text
application (PSR-15 handler)
        │
kariricode/runtime ── PSR-7 / PSR-15 boundary (kariricode/http), PSR-3 logging, PSR-11 factory
        │
FrankenPHP · RoadRunner · Swoole · PHP-FPM
```

Other components integrate through contracts, not code dependencies: stateful registries (e.g. tenancy) implement `Sandboxable`; the framework registers the runtime through `RuntimeServiceProvider` ([ADR-004](docs/adr/ADR-004-framework-integration-boundary.md)); kariricode/error-handling, or any implementation of kariricode/contract's `ErrorHandling\ErrorHandler`, is the process-level net the runtime installs ([ADR-009](docs/adr/ADR-009-the-error-handler.md)). The runtime depends only on PSR packages, kariricode/contract and kariricode/exception.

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
| RT_9440 | `ResponseNotSentException` | `refusedBySwoole()` | `$contentLength` | Swoole refused the content of a response; the request counts as failed and the client gets no body |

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

This revision declares KaririCode Specification 4.11.0, ARFA 1.3 level 1 and ASVS 5.0 level 2 (`composer.json`, `extra.kariricode`). Its quality record is [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md).

The records of earlier versions stay in [docs/quality](docs/quality).

| Standard | Declared in `composer.json` |
|---|---|
| KaririCode Specification | 4.11.0 |
| ARFA | 1.3, level 1 |
| OWASP ASVS | 5.0, level 2 |
| Error codes | RT 9400–9499 |

The ASVS 5.0 requirements, one by one, with the tests behind them:
[SECURITY.md](SECURITY.md#asvs-50-requirement-map).

## Compatibility

The 34 public types tagged `@api` are covered: within 6.x, a release does not remove or rename a type, a public method, a public property, a constant or an enum case, and does not change a signature in a way that breaks a caller (KaririCode Specification 4.11.0 §32.3). 6.3.0 makes one exception, for security: while a request is open, `RequestSandbox::register()` calls the service's `snapshot()`, and what that throws reaches the caller ([ADR-012](docs/adr/ADR-012-services-registered-during-a-request.md)). Message texts, performance and cache or serialized formats are not part of the promise.

## Development

The tools come from [KaririCode Devkit](https://github.com/KaririCode-PHP/devkit)
(`kcode`), with the configs committed here
([ADR-007](docs/adr/ADR-007-toolchain-through-kcode.md)). Install once the release
that [ci.yml](.github/workflows/ci.yml) pins by version and SHA-256, then run the
commands below.

```bash
composer install && kcode init   # the runtime, then the toolchain pinned in devkit.php
composer check                   # style, PHPStan max, Psalm 1, complexity, the three suites, mutation
composer test                    # unit, integration (PHP's built-in server) and conformance suites
composer mutation                # Infection: MSI ≥ 80
composer security                # validate, audit of both locks, secret scan, fail-closed tests
composer sbom                    # CycloneDX 1.5
composer perf-cachegrind         # the instruction lane of §13.4, under Valgrind (ADR-011)
```

The measured results are in [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md); the threat model in [SECURITY.md](SECURITY.md); how to contribute in [CONTRIBUTING.md](CONTRIBUTING.md). Design decisions: [ADR-001](docs/adr/ADR-001-driver-abstraction.md) to [ADR-012](docs/adr/ADR-012-services-registered-during-a-request.md). Full specification and errata: [SPEC-001](docs/spec/SPEC-001-runtime-v4.md). Changes: [CHANGELOG](CHANGELOG.md).

## Documentation

- [SPEC-001 — KaririCode\Runtime](docs/spec/SPEC-001-runtime-v4.md)
- [Architecture decision records](docs/adr) (12)
- [QD-V4110-COMPLIANCE: kariricode/runtime 6.3.0](docs/quality/QD-V4110-COMPLIANCE.md)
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
