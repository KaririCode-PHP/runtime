<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Spiral\RoadRunner\Http\PSR7WorkerInterface;
use Spiral\RoadRunner\WorkerInterface;
use Throwable;

/**
 * Scripted RoadRunner worker. Each waitRequest() consumes the next
 * entry: a request, a Throwable (malformed payload) or null (stop).
 * After stop() is called, the next waitRequest() returns null, as
 * RoadRunner does when it answers the stop handshake.
 */
final class FakePsr7Worker implements PSR7WorkerInterface
{
    /** @var list<ResponseInterface> */
    public array $responses = [];

    public bool $stopHandshakeSent = false;

    /**
     * @param list<ServerRequestInterface|Throwable|null> $script
     */
    public function __construct(
        private array $script,
        private readonly WorkerInterface $worker,
    ) {
    }

    public function waitRequest(): ?ServerRequestInterface
    {
        if ($this->stopHandshakeSent) {
            return null;
        }

        $next = array_shift($this->script);

        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }

    public function respond(ResponseInterface $response): void
    {
        $this->responses[] = $response;
    }

    public function getWorker(): WorkerInterface
    {
        return $this->worker;
    }
}
