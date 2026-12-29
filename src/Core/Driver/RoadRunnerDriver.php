<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Core\Driver;

use KaririCode\Http\Core\Factory\HttpFactory;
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
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Http\PSR7WorkerInterface;
use Spiral\RoadRunner\Worker;
use Throwable;

// ── RoadRunnerDriver ─────────────────────────────────────────────────
// RoadRunner http plugin, following the official PHP worker loop:
//
//   waitRequest() throws  → 400 and keep serving (malformed payload)
//   waitRequest() null    → RoadRunner asked this worker to stop
//   handler throws        → generic 500 via respond(); the exception
//                           goes to PSR-3, never to RoadRunner/client
//
// Recycling uses the documented handshake: WorkerInterface::stop()
// followed by `continue`. RoadRunner answers with a stop command, so
// the next waitRequest() returns null and the loop ends cleanly —
// exiting without it looks like a crashed worker (ADR-005).
//
// Only RR_MODE=http is served: RoadRunner also spawns jobs, grpc and
// temporal workers with other RR_MODE values.
// ─────────────────────────────────────────────────────────────────────

/**
 * Serves RoadRunner's http plugin with the official PSR-7 worker loop:
 * a malformed payload gets a 400 and the loop goes on, a handler failure a
 * generic 500, and recycling uses the stop handshake.
 *
 * Preconditions: RR_MODE=http, spiral/roadrunner-http and kariricode/http;
 * serve() outside RoadRunner fails with RT_9401. A worker may be injected
 * for tests.
 *
 * Thread-safety: one instance per worker process, serving one request at a
 * time.
 *
 * Side effects: reads requests from and writes responses to the RoadRunner
 * relay; calls gc_collect_cycles() after each response.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Http\Core\Factory\HttpFactory;
 * use KaririCode\Runtime\Core\Driver\RoadRunnerDriver;
 * use KaririCode\Runtime\Core\Http\HttpMessageFactory;
 * use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
 * use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
 * use Psr\Http\Message\ResponseInterface;
 * use Psr\Http\Message\ServerRequestInterface;
 * use Psr\Http\Server\RequestHandlerInterface;
 * use Spiral\RoadRunner\Http\PSR7WorkerInterface;
 * use Spiral\RoadRunner\WorkerInterface;
 *
 * $handler = new class implements RequestHandlerInterface {
 *     public function handle(ServerRequestInterface $request): ResponseInterface
 *     {
 *         return (new HttpFactory())->createResponse(204);
 *     }
 * };
 * // stands in for the RoadRunner server: one request, then the order to stop
 * $worker = new class implements PSR7WorkerInterface {
 *     public array $statuses = [];
 *     private int $waiting = 1;
 *
 *     public function waitRequest(): ?ServerRequestInterface
 *     {
 *         return $this->waiting-- > 0
 *             ? (new HttpFactory())->createServerRequest('GET', '/orders')
 *             : null;
 *     }
 *
 *     public function respond(ResponseInterface $response): void
 *     {
 *         $this->statuses[] = $response->getStatusCode();
 *     }
 *
 *     public function getWorker(): WorkerInterface
 *     {
 *         throw new LogicException('Asked for only when the worker recycles.');
 *     }
 * };
 * $driver = new RoadRunnerDriver(
 *     new RequestSandbox(),
 *     new WorkerLifecycle(),
 *     new HttpMessageFactory(),
 *     $worker,
 * );
 * $driver->serve($handler);
 *
 * assert($worker->statuses === [204]);
 * ```
 *
 * References: ADR-003, ADR-005; SPEC-001 §4. ARFA 1.3 P4: transport
 * adapter.
 *
 * @see https://github.com/roadrunner-php/http
 *
 * @api
 */
final class RoadRunnerDriver implements RuntimeDriver
{
    private WorkerConfig $config;

    private readonly RequestCycle $cycle;

    /**
     * @param PSR7WorkerInterface|null $worker injected in tests; connected lazily in serve() otherwise
     */
    public function __construct(
        RequestSandbox $sandbox,
        private readonly WorkerLifecycle $lifecycle,
        private readonly HttpMessageFactory $messageFactory,
        private readonly ?PSR7WorkerInterface $worker = null,
    ) {
        $this->cycle = new RequestCycle($sandbox, $lifecycle);
        $this->config = new WorkerConfig(DriverType::RoadRunner);
    }

    #[\Override]
    public static function isAvailable(): bool
    {
        return new Environment()->get('RR_MODE') === 'http'
            && class_exists(PSR7Worker::class)
            && HttpMessageFactory::isAvailable();
    }

    #[\Override]
    public function configure(WorkerConfig $config): void
    {
        $this->config = $config;
    }

    #[\Override]
    public function serve(RequestHandlerInterface $handler): void
    {
        $worker = $this->worker ?? $this->connect();
        $stopRequested = false;

        $this->lifecycle->emit(WorkerEvent::Started);

        while (true) {
            try {
                $request = $worker->waitRequest();
            } catch (Throwable $exception) {
                $this->lifecycle->requestRejected($exception);
                $worker->respond($this->messageFactory->badRequestResponse());

                continue;
            }

            if ($request === null) {
                break;
            }

            $this->cycle->runWithCorrelation(
                static function () use ($worker, $handler, $request): void {
                    $worker->respond($handler->handle($request));
                },
                function (?string $correlationId) use ($worker): void {
                    $worker->respond($this->messageFactory->serverErrorResponse($correlationId));
                },
            );

            gc_collect_cycles();

            if ($stopRequested) {
                continue;
            }

            $reason = $this->config->recycleReason($this->cycle->requestsServed, memory_get_usage(true));

            if ($reason !== null) {
                $this->lifecycle->recycling($reason);
                $worker->getWorker()->stop();
                $stopRequested = true;
            }
        }

        $this->lifecycle->emit(WorkerEvent::Stopping);
    }

    #[\Override]
    public function metrics(): RuntimeResult
    {
        return $this->cycle->metrics(DriverType::RoadRunner);
    }

    private function connect(): PSR7WorkerInterface
    {
        if (!self::isAvailable()) {
            throw DriverUnavailableException::roadRunnerHttp();
        }

        $psr17 = new HttpFactory();

        return new PSR7Worker(worker: Worker::create(), requestFactory: $psr17, streamFactory: $psr17, uploadsFactory: $psr17);
    }
}
