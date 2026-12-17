<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Core\Driver;

use KaririCode\Runtime\Configuration\Environment;
use KaririCode\Runtime\Contract\RuntimeDriver;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Exception\ConfigurationException;
use KaririCode\Runtime\Core\Http\HttpMessageFactory;
use KaririCode\Runtime\Core\Lifecycle\RequestCycle;
use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\ValueObject\RuntimeResult;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use KaririCode\Http\Core\Factory\HttpFactory;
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
 *     Runtime::boot(new WorkerConfig(DriverType::RoadRunner, memoryLimitMb: 256))->run($kernel);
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

            $this->cycle->run(
                static function () use ($worker, $handler, $request): void {
                    $worker->respond($handler->handle($request));
                },
                function () use ($worker): void {
                    $worker->respond($this->messageFactory->serverErrorResponse());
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
            throw ConfigurationException::driverUnavailable(
                DriverType::RoadRunner->value,
                'RR_MODE=http (set by RoadRunner) plus spiral/roadrunner-http and kariricode/http',
            );
        }

        $psr17 = new HttpFactory();

        return new PSR7Worker(worker: Worker::create(), requestFactory: $psr17, streamFactory: $psr17, uploadsFactory: $psr17);
    }
}
