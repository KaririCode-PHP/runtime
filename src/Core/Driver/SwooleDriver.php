<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Core\Driver;

use KaririCode\Runtime\Contract\RuntimeDriver;
use KaririCode\Runtime\Core\Http\HttpMessageFactory;
use KaririCode\Runtime\Core\Lifecycle\RequestCycle;
use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Exception\ResponseNotSentException;
use KaririCode\Runtime\ValueObject\ListenAddress;
use KaririCode\Runtime\ValueObject\RuntimeResult;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;
use Throwable;

// ── SwooleDriver ─────────────────────────────────────────────────────
// Swoole (or OpenSwoole, whose v22+ keeps the \Swoole namespace)
// HTTP server started by the runtime itself.
//
// Sequential mode: enable_coroutine is disabled so each worker process
// handles one request at a time. With coroutines, requests interleave
// inside one process and the process-global RequestSandbox would
// restore one request's state over another's (ADR-006). Concurrency
// comes from worker_num processes, as in FrankenPHP and RoadRunner.
//
// Per-process state is (re)initialised on workerStart, after fork:
// Started is emitted by each worker (not by the master) and metrics
// start at the worker's own birth.
//
// Multi-value headers are passed to Response::header() as one array:
// repeated calls with the same key overwrite, which would drop all but
// the last Set-Cookie. Selection is always explicit (never detected).
//
// The whole body is read before the status and the headers are set:
// Swoole keeps them until end(), so a body that failed after them would
// leave them in the generic 500.
//
// end() returns false when the client has left, which is no failure of
// the request, and when the server refuses the content. Swoole 6 and
// OpenSwoole 25 say isWritable() is false after both, so the code of the
// last error tells them apart.
// ─────────────────────────────────────────────────────────────────────

/**
 * Starts a Swoole (or OpenSwoole 22+) HTTP server in sequential mode, so
 * each worker process serves one request at a time and the process-wide
 * RequestSandbox stays sound.
 *
 * Preconditions: ext-swoole or ext-openswoole, kariricode/http; selected explicitly, never detected; the listen
 * address, worker count, max_request and HTTP/2 come from WorkerConfig.
 *
 * Thread-safety: one instance per server; per-worker state is reset on
 * workerStart, after the fork.
 *
 * Side effects: binds the listen address, forks worker processes and blocks
 * in Server::start() until the server shuts down.
 *
 * Example:
 *
 * ```php
 * // illustrative: needs ext-swoole or OpenSwoole, and starts an HTTP server
 * use KaririCode\Runtime\Core\Driver\SwooleDriver;
 * use KaririCode\Runtime\Core\Http\HttpMessageFactory;
 * use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
 * use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
 * use KaririCode\Runtime\Enum\DriverType;
 * use KaririCode\Runtime\ValueObject\WorkerConfig;
 *
 * $driver = new SwooleDriver(new RequestSandbox(), new WorkerLifecycle(), new HttpMessageFactory());
 * $driver->configure(new WorkerConfig(DriverType::Swoole, workers: 8, listen: '[::]:8080'));
 * $driver->serve($kernel);   // the application's PSR-15 handler
 * ```
 *
 * References: ADR-006; SPEC-001 §4, §10. ARFA 1.3 P4: transport adapter.
 *
 * @see https://wiki.swoole.com/
 *
 * @api
 */
final class SwooleDriver implements RuntimeDriver
{
    /** SWOOLE_ERROR_DATA_LENGTH_TOO_LARGE, which Swoole and OpenSwoole share. */
    private const int CONTENT_TOO_LARGE = 1203;

    private WorkerConfig $config;

    private RequestCycle $cycle;

    public function __construct(
        private readonly RequestSandbox $sandbox,
        private readonly WorkerLifecycle $lifecycle,
        private readonly HttpMessageFactory $messageFactory,
    ) {
        $this->cycle = new RequestCycle($sandbox, $lifecycle);
        $this->config = new WorkerConfig(DriverType::Swoole);
    }

    #[\Override]
    public static function isAvailable(): bool
    {
        return (extension_loaded('swoole') || extension_loaded('openswoole'))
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
        $address = ListenAddress::fromString($this->config->listen);

        $server = $address->isIpv6
            ? new Server($address->host, $address->port, SWOOLE_BASE, SWOOLE_SOCK_TCP6)
            : new Server($address->host, $address->port);

        $server->set([
            'worker_num' => $this->config->workers,
            'max_request' => $this->config->maxRequests,
            'open_http2_protocol' => $this->config->http2,
            'enable_coroutine' => false,
        ]);

        $server->on('workerStart', function (): void {
            $this->cycle = new RequestCycle($this->sandbox, $this->lifecycle);
            $this->lifecycle->emit(WorkerEvent::Started);
        });

        $server->on('request', function (Request $request, Response $response) use ($handler): void {
            $this->cycle->run(
                function () use ($handler, $request, $response): void {
                    $this->write($response, $handler->handle($this->toServerRequest($request)));
                },
                function () use ($response): void {
                    try {
                        if ($response->isWritable() === true) {
                            $this->write($response, $this->messageFactory->serverErrorResponse());
                        }
                    } catch (Throwable) {
                        // The first failure is recorded; a second one must not end the worker
                    }
                },
            );

            gc_collect_cycles();
        });

        $server->on('workerStop', function (): void {
            $this->lifecycle->emit(WorkerEvent::Stopping);
        });

        $server->start();
    }

    #[\Override]
    public function metrics(): RuntimeResult
    {
        return $this->cycle->metrics(DriverType::Swoole);
    }

    private function toServerRequest(Request $request): ServerRequestInterface
    {
        return $this->messageFactory->fromSwoole(
            server: self::arrayOrEmpty($request->server),
            headers: self::arrayOrEmpty($request->header),
            cookies: self::arrayOrEmpty($request->cookie),
            query: self::arrayOrEmpty($request->get),
            parsedBody: is_array($request->post) ? $request->post : null,
            files: self::arrayOrEmpty($request->files),
            body: self::stringOrEmpty($request->rawContent()),
        );
    }

    private function write(Response $response, ResponseInterface $psrResponse): void
    {
        $body = $psrResponse->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        $content = $body->getContents();

        $response->status($psrResponse->getStatusCode(), $psrResponse->getReasonPhrase());

        foreach ($psrResponse->getHeaders() as $name => $values) {
            $response->header((string) $name, $values);
        }

        if ($response->end($content) === false && ($response->isWritable() === true || self::lastError() === self::CONTENT_TOO_LARGE)) {
            throw ResponseNotSentException::refusedBySwoole(strlen($content));
        }
    }

    /** OpenSwoole has the function in a class of its own. */
    private static function lastError(): int
    {
        foreach (['swoole_last_error', 'OpenSwoole\Util::getLastErrorCode'] as $function) {
            if (is_callable($function)) {
                return self::intOrZero($function());
            }
        }

        return 0;
    }

    /**
     * Swoole leaves request arrays null when absent; stub typings vary
     * between Swoole and OpenSwoole, so normalise defensively.
     *
     * @return array<array-key, mixed>
     */
    private static function arrayOrEmpty(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function intOrZero(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }

    /** rawContent() returns false when Swoole fails to read the body. */
    private static function stringOrEmpty(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
