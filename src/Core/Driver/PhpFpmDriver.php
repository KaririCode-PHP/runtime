<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Core\Driver;

use KaririCode\Runtime\Contract\RuntimeDriver;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Core\Http\HttpMessageFactory;
use KaririCode\Runtime\Core\Lifecycle\RequestCycle;
use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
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

/**
 * Serves the single request of a classic SAPI execution (PHP-FPM, CGI,
 * mod_php, FrankenPHP classic mode) through the same RequestCycle as the
 * persistent drivers.
 *
 * Preconditions: kariricode/http; process limits belong
 * to php-fpm (pm.max_children, pm.max_requests), so configure() keeps
 * nothing.
 *
 * Thread-safety: one request per process.
 *
 * Side effects: reads the superglobals and emits the response through the
 * SAPI.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Http\Core\Factory\HttpFactory;
 * use KaririCode\Runtime\Core\Driver\PhpFpmDriver;
 * use KaririCode\Runtime\Core\Http\HttpMessageFactory;
 * use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
 * use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
 * use Psr\Http\Message\ResponseInterface;
 * use Psr\Http\Message\ServerRequestInterface;
 * use Psr\Http\Server\RequestHandlerInterface;
 *
 * $handler = new class implements RequestHandlerInterface {
 *     public function handle(ServerRequestInterface $request): ResponseInterface
 *     {
 *         return (new HttpFactory())->createResponse(204);
 *     }
 * };
 * $driver = new PhpFpmDriver(new RequestSandbox(), new WorkerLifecycle(), new HttpMessageFactory());
 * $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/orders'] + $_SERVER;
 * $driver->serve($handler);   // one request, read from the superglobals
 *
 * assert($driver->metrics()->requestsHandled === 1 && http_response_code() === 204);
 * ```
 *
 * References: ADR-001; SPEC-001 §4. ARFA 1.3 P4: transport adapter.
 *
 * @see https://www.php.net/manual/en/install.fpm.php
 *
 * @api
 */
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

        $this->cycle->runWithCorrelation(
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
