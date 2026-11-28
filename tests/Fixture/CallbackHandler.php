<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CallbackHandler implements RequestHandlerInterface
{
    /** @var list<ServerRequestInterface> */
    public array $received = [];

    /**
     * @param Closure(ServerRequestInterface): ResponseInterface $respond
     */
    public function __construct(
        private readonly Closure $respond,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->received[] = $request;

        return ($this->respond)($request);
    }
}
