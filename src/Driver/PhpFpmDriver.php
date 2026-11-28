<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Driver;

use KaririCode\Runtime\Contract\RuntimeDriver;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Http\HttpMessageFactory;
use KaririCode\Runtime\Lifecycle\RequestCycle;
use KaririCode\Runtime\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Sandbox\RequestSandbox;
use KaririCode\Runtime\ValueObject\RuntimeResult;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use Psr\Http\Server\RequestHandlerInterface;

// ── PhpFpmDriver ─────────────────────────────────────────────────────
// Classic request-per-execution SAPIs: PHP-FPM, CGI, mod_php and
// FrankenPHP classic mode. serve() handles exactly one request.
//
// Same RequestCycle as the persistent drivers, so hooks and metrics
// behave identically; the sandbox is a no-op cost because the process
// state dies with the request anyway. Process lifecycle (pm.max_children,
// pm.max_requests) belongs to php-fpm, so configure() has nothing to do.
// ─────────────────────────────────────────────────────────────────────

final class PhpFpmDriver implements RuntimeDriver
{
    private readonly RequestCycle $cycle;

    public function __construct(
        RequestSandbox $sandbox,
        private readonly WorkerLifecycle $lifecycle,
        private readonly HttpMessageFactory $messageFactory,
    ) {
        $this->cycle = new RequestCycle($sandbox, $lifecycle);
    }

    #[\Override]
    public static function isAvailable(): bool
    {
        return HttpMessageFactory::canCreateServerRequests();
    }

    #[\Override]
    public function configure(WorkerConfig $config): void {}

    #[\Override]
    public function serve(RequestHandlerInterface $handler): void
    {
        $this->lifecycle->emit(WorkerEvent::Started);

        $this->cycle->run(
            function () use ($handler): void {
                $this->messageFactory->emit($handler->handle($this->messageFactory->fromGlobals()));
            },
            $this->messageFactory->emitServerError(...),
        );

        $this->lifecycle->emit(WorkerEvent::Stopping);
    }

    #[\Override]
    public function metrics(): RuntimeResult
    {
        return $this->cycle->metrics(DriverType::PhpFpm);
    }
}
