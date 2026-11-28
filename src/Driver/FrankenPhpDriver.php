<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Driver;

use KaririCode\Runtime\Configuration\Environment;
use KaririCode\Runtime\Contract\RuntimeDriver;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Exception\ConfigurationException;
use KaririCode\Runtime\Http\HttpMessageFactory;
use KaririCode\Runtime\Lifecycle\RequestCycle;
use KaririCode\Runtime\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Sandbox\RequestSandbox;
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
            throw ConfigurationException::driverUnavailable(
                DriverType::FrankenPhp->value,
                'the FrankenPHP SAPI (frankenphp_handle_request() is undefined)',
            );
        }

        ignore_user_abort(true);

        $this->lifecycle->emit(WorkerEvent::Started);

        $handleRequest = function () use ($handler): void {
            $this->cycle->run(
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
