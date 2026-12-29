<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Core\Driver;

use KaririCode\Runtime\Configuration\Environment;
use KaririCode\Runtime\Contract\RuntimeDriver;
use KaririCode\Runtime\Core\Http\HttpMessageFactory;
use KaririCode\Runtime\Core\Lifecycle\RequestCycle;
use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Exception\DriverUnavailableException;
use KaririCode\Runtime\ValueObject\RuntimeResult;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use Psr\Http\Server\RequestHandlerInterface;

// ── FrankenPhpDriver ─────────────────────────────────────────────────
// FrankenPHP worker mode, structured like the official worker script
// and Symfony 7.4's FrankenPhpWorkerRunner:
//
//   ignore_user_abort(true)
//   while (frankenphp_handle_request($callback)) {   // false = stop
//       gc_collect_cycles();                           // after response
//       recycle check → break
//   }
//
// frankenphp_handle_request() discards the callback's return value, so
// the recycle decision must live in the loop, never in the callback
// (ADR-005). ignore_user_abort(true) keeps aborted connections from
// wedging worker threads (php/frankenphp#2186).
//
// Available only in worker mode: frankenphp_handle_request() is also
// defined in classic mode, where FRANKENPHP_WORKER is absent.
// ─────────────────────────────────────────────────────────────────────

/**
 * Serves requests in FrankenPHP's worker mode: one frankenphp_handle_request()
 * call per request, with garbage collection and the recycle decision in the
 * loop after each response.
 *
 * Preconditions: FrankenPHP in worker mode (frankenphp_handle_request()
 * defined and FRANKENPHP_WORKER set), kariricode/http;
 * serve() outside the SAPI fails with RT_9401.
 *
 * Thread-safety: one instance per worker thread, serving one request at a
 * time.
 *
 * Side effects: reads the superglobals FrankenPHP fills per request, emits
 * the response through the SAPI, calls ignore_user_abort(true) and
 * gc_collect_cycles().
 *
 * Example:
 *
 * ```php
 * // illustrative: needs a FrankenPHP server running this script in worker mode
 * use KaririCode\Runtime\Core\Driver\FrankenPhpDriver;
 * use KaririCode\Runtime\Core\Http\HttpMessageFactory;
 * use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
 * use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
 * use KaririCode\Runtime\Enum\DriverType;
 * use KaririCode\Runtime\ValueObject\WorkerConfig;
 *
 * $driver = new FrankenPhpDriver(
 *     new RequestSandbox(),
 *     new WorkerLifecycle(),
 *     new HttpMessageFactory(),
 * );
 * $driver->configure(new WorkerConfig(DriverType::FrankenPhp, maxRequests: 1000));
 * $driver->serve($kernel);   // the application's PSR-15 handler; returns when the worker recycles
 * ```
 *
 * References: ADR-003, ADR-005; SPEC-001 §4. ARFA 1.3 P4: transport
 * adapter.
 *
 * @see https://frankenphp.dev/docs/worker/
 *
 * @api
 */
final class FrankenPhpDriver implements RuntimeDriver
{
    private WorkerConfig $config;

    private readonly RequestCycle $cycle;

    public function __construct(
        RequestSandbox $sandbox,
        private readonly WorkerLifecycle $lifecycle,
        private readonly HttpMessageFactory $messageFactory,
    ) {
        $this->cycle = new RequestCycle($sandbox, $lifecycle);
        $this->config = new WorkerConfig(DriverType::FrankenPhp);
    }

    #[\Override]
    public static function isAvailable(): bool
    {
        return function_exists('frankenphp_handle_request')
            && new Environment()->isEnabled('FRANKENPHP_WORKER')
            && HttpMessageFactory::canCreateServerRequests();
    }

    #[\Override]
    public function configure(WorkerConfig $config): void
    {
        $this->config = $config;
    }

    #[\Override]
    public function serve(RequestHandlerInterface $handler): void
    {
        if (!function_exists('frankenphp_handle_request')) {
            throw DriverUnavailableException::frankenPhpSapi();
        }

        ignore_user_abort(true);

        $this->lifecycle->emit(WorkerEvent::Started);

        $handleRequest = function () use ($handler): void {
            $this->cycle->runWithCorrelation(
                function () use ($handler): void {
                    $this->messageFactory->emit($handler->handle($this->messageFactory->fromGlobals()));
                },
                $this->messageFactory->emitServerError(...),
            );
        };

        while (frankenphp_handle_request($handleRequest)) {
            gc_collect_cycles();

            $reason = $this->config->recycleReason($this->cycle->requestsServed, memory_get_usage(true));

            if ($reason !== null) {
                $this->lifecycle->recycling($reason);

                break;
            }
        }

        $this->lifecycle->emit(WorkerEvent::Stopping);
    }

    #[\Override]
    public function metrics(): RuntimeResult
    {
        return $this->cycle->metrics(DriverType::FrankenPhp);
    }
}
