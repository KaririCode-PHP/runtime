<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Core\Driver;

use KaririCode\Http\Core\Message\Response;
use KaririCode\Http\Core\Message\Stream;
use KaririCode\Runtime\Core\Driver\SwooleDriver;
use KaririCode\Runtime\Core\Http\HttpMessageFactory;
use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Exception\ResponseNotSentException;
use KaririCode\Runtime\Exception\SandboxException;
use KaririCode\Runtime\Tests\Fixture\BrokenBody;
use KaririCode\Runtime\Tests\Fixture\CallbackHandler;
use KaririCode\Runtime\Tests\Fixture\RecordingHook;
use KaririCode\Runtime\Tests\Fixture\RecordingLogger;
use KaririCode\Runtime\Tests\Fixture\StatefulService;
use KaririCode\Runtime\Tests\Fixture\SwooleRequest;
use KaririCode\Runtime\Tests\Fixture\SwooleResponse;
use KaririCode\Runtime\Tests\Fixture\SwooleServer;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LogLevel;
use stdClass;

/**
 * Runs the driver against the stand-ins for Swoole's classes
 * (tests/Fixture/swoole_polyfill.php): what the driver hands to the server
 * and to each response, not what Swoole does with it.
 */
final class SwooleDriverTest extends TestCase
{
    private RecordingHook $hook;

    private RecordingLogger $logger;

    private RequestSandbox $sandbox;

    private SwooleDriver $driver;

    protected function setUp(): void
    {
        if (extension_loaded('swoole') || extension_loaded('openswoole')) {
            self::markTestSkipped('Swoole is loaded here: its classes cannot be replaced.');
        }

        SwooleResponse::reset();
        $this->hook = new RecordingHook();
        $this->sandbox = new RequestSandbox();
        $this->logger = new RecordingLogger();
        $lifecycle = new WorkerLifecycle($this->logger);
        $lifecycle->addHook($this->hook);
        $this->driver = new SwooleDriver($this->sandbox, $lifecycle, new HttpMessageFactory());
    }

    #[Test]
    public function startsTheServerWithTheSettingsOfTheWorker(): void
    {
        $this->driver->configure(new WorkerConfig(DriverType::Swoole, maxRequests: 9, workers: 2, listen: '127.0.0.1:8080', http2: true));

        $server = $this->serve(new CallbackHandler(static fn() => new Response(204)));

        self::assertSame(['127.0.0.1', 8080, SWOOLE_SOCK_TCP], [$server->host, $server->port, $server->socketType]);
        self::assertSame(['worker_num' => 2, 'max_request' => 9, 'open_http2_protocol' => true, 'enable_coroutine' => false], $server->settings);
    }

    #[Test]
    public function anIpv6AddressOpensAnIpv6Socket(): void
    {
        $this->driver->configure(new WorkerConfig(DriverType::Swoole, listen: '[::1]:8080'));

        $server = $this->serve(new CallbackHandler(static fn() => new Response(204)));

        self::assertSame(['::1', 8080, SWOOLE_BASE, SWOOLE_SOCK_TCP6], [$server->host, $server->port, $server->mode, $server->socketType]);
    }

    #[Test]
    public function writesTheStatusTheHeadersEveryCookieAndTheWholeBody(): void
    {
        $handler = new CallbackHandler(static function (ServerRequestInterface $request): Response {
            $body = Stream::fromString((string) $request->getBody());
            $body->seek(0, SEEK_END);

            return new Response(201, 'Made', ['Location' => '/orders/7', 'Set-Cookie' => ['a=1', 'b=2']], $body);
        });

        $server = $this->serve($handler, new SwooleRequest('POST', '/orders', ['host' => 'shop.test'], '{"quantity":2}'));

        self::assertSame('POST', $handler->received[0]->getMethod());
        self::assertSame('http://shop.test/orders', (string) $handler->received[0]->getUri());
        self::assertSame([201, 'Made'], [$server->responses[0]->status, $server->responses[0]->reason]);
        self::assertSame(['Location' => ['/orders/7'], 'Set-Cookie' => ['a=1', 'b=2']], $server->responses[0]->headers);
        self::assertSame(['{"quantity":2}'], $server->responses[0]->sent);
    }

    #[Test]
    public function theQueryTheFormAndTheCookiesReachTheHandler(): void
    {
        $request = new SwooleRequest('POST', '/orders');
        $request->get = ['page' => '2'];
        $request->post = ['quantity' => '3'];
        $request->cookie = ['sid' => 'abc'];
        $handler = new CallbackHandler(static fn(): Response => new Response(204));

        $this->serve($handler, $request);

        self::assertSame(['page' => '2'], $handler->received[0]->getQueryParams());
        self::assertSame(['quantity' => '3'], $handler->received[0]->getParsedBody());
        self::assertSame(['sid' => 'abc'], $handler->received[0]->getCookieParams());
    }

    #[Test]
    public function aRequestWhoseBodyCannotBeReadHasAnEmptyBody(): void
    {
        $handler = new CallbackHandler(static fn(): Response => new Response(204));

        $this->serve($handler, new SwooleRequest('GET', '/', null, false));

        self::assertSame('', (string) $handler->received[0]->getBody());
        self::assertSame([], $handler->received[0]->getQueryParams());
        self::assertNull($handler->received[0]->getParsedBody());
    }

    #[Group('fail-closed')]
    #[Test]
    public function aHandlerFailureAnswersTheGeneric500AndTheNextRequestIsServed(): void
    {
        $handler = new CallbackHandler(static fn(ServerRequestInterface $request): Response => match ($request->getUri()->getPath()) {
            '/boom' => throw new LogicException('connection to db.internal refused'),
            default => new Response(200, '', [], Stream::fromString('ok')),
        });

        $server = $this->serve($handler, new SwooleRequest('GET', '/boom'), new SwooleRequest('GET', '/'));

        $this->assertGeneric500($server->responses[0]);
        self::assertSame(['ok'], $server->responses[1]->sent);
        self::assertSame([1, 1], [$this->driver->metrics()->requestsHandled, $this->driver->metrics()->requestsFailed]);
    }

    #[Group('fail-closed')]
    #[Test]
    public function nothingOfAResponseWhoseBodyFailsReachesTheGeneric500(): void
    {
        $handler = new CallbackHandler(static fn(): Response => new Response(200, '', ['Set-Cookie' => ['sid=abc'], 'Cache-Control' => 'public'], new BrokenBody('first row;')));

        $server = $this->serve($handler, new SwooleRequest('GET', '/report'));

        $this->assertGeneric500($server->responses[0]);
    }

    #[Group('fail-closed')]
    #[Test]
    public function aResponseThatTheServerRefusesIsAFailureThatIsLogged(): void
    {
        SwooleResponse::$limit = 50;
        $this->serve($this->bodies(str_repeat('x', 51), str_repeat('x', 50)), new SwooleRequest('GET', '/'), new SwooleRequest('GET', '/'));

        self::assertSame([[], [str_repeat('x', 50)]], $this->sent(), 'the response is closed after the refusal: nothing else can be sent');
        self::assertSame([1, 1], [$this->driver->metrics()->requestsHandled, $this->driver->metrics()->requestsFailed]);
        self::assertEquals([ResponseNotSentException::refusedBySwoole(51)->getMessage()], array_map(static fn(mixed $failure): string => $failure instanceof ResponseNotSentException ? $failure->getMessage() : '', $this->logged()));
    }

    #[Test]
    public function aClientThatLeftIsNoFailureOfTheRequest(): void
    {
        SwooleResponse::$clientLeft = true;
        $this->serve($this->bodies('ok'), new SwooleRequest('GET', '/'));

        self::assertSame([1, 0], [$this->driver->metrics()->requestsHandled, $this->driver->metrics()->requestsFailed]);
        self::assertSame([], $this->logged());
    }

    #[Group('fail-closed')]
    #[Test]
    public function aResponseStillOpenAfterTheRefusalGetsTheGeneric500(): void
    {
        SwooleResponse::$limit = 50;
        SwooleResponse::$openAfterRefusal = true;
        $this->serve($this->bodies(str_repeat('x', 51)), new SwooleRequest('GET', '/'));

        self::assertSame([['{"error":"Internal Server Error"}']], $this->sent());
        self::assertSame(500, SwooleServer::$last?->responses[0]->status);
    }

    #[Group('fail-closed')]
    #[Test]
    public function aGeneric500ThatIsRefusedTooDoesNotEndTheWorker(): void
    {
        SwooleResponse::$limit = 5;
        SwooleResponse::$openAfterRefusal = true;
        $this->serve($this->bodies('too long', 'ok'), new SwooleRequest('GET', '/'), new SwooleRequest('GET', '/'));

        self::assertSame([[], ['ok']], $this->sent());
        self::assertSame([1, 1], [$this->driver->metrics()->requestsHandled, $this->driver->metrics()->requestsFailed]);
        self::assertCount(1, $this->logged(), 'the first failure is the one that is logged');
    }

    #[Test]
    public function aServiceRegisteredDuringARequestIsRestoredAfterIt(): void
    {
        $service = new StatefulService(['tenant' => null]);
        $handler = new CallbackHandler(function () use ($service): Response {
            $this->sandbox->register('tenant', $service);
            $before = $service->state['tenant'];
            $service->state['tenant'] = 'acme';

            return new Response(200, '', [], Stream::fromString(is_string($before) ? $before : 'clean'));
        });

        $server = $this->serve($handler, new SwooleRequest('GET', '/'), new SwooleRequest('GET', '/'));

        self::assertSame([['clean'], ['clean']], [$server->responses[0]->sent, $server->responses[1]->sent]);
    }

    #[Test]
    public function theWorkerEmitsItsEventsAndCountsItsOwnRequests(): void
    {
        $handler = new CallbackHandler(static fn(): Response => new Response(204));

        $this->serve($handler, new SwooleRequest('GET', '/'));
        self::assertSame([WorkerEvent::Started, WorkerEvent::RequestBegin, WorkerEvent::RequestEnd, WorkerEvent::Stopping], $this->hook->events);

        $this->serve($handler, new SwooleRequest('GET', '/'));
        self::assertSame(1, $this->driver->metrics()->requestsHandled, 'each worker process counts from its own start');
    }

    #[Test]
    public function collectsGarbageAfterEveryResponse(): void
    {
        $runs = gc_status()['runs'];
        $handler = new CallbackHandler(static function (): Response {
            $cycle = new stdClass();
            $cycle->self = $cycle; // garbage only the cycle collector frees

            return new Response(204);
        });

        $this->serve($handler, new SwooleRequest('GET', '/'), new SwooleRequest('GET', '/'));

        self::assertGreaterThanOrEqual(2, gc_status()['runs'] - $runs);
    }

    #[Group('fail-closed')]
    #[Test]
    public function aServiceThatCannotBeRestoredEndsTheWorker(): void
    {
        $this->sandbox->register('tenant', new StatefulService(failOnRestore: true));
        $handler = new CallbackHandler(static fn(): Response => new Response(200, '', [], Stream::fromString('ok')));
        $failure = null;

        try {
            $this->serve($handler, new SwooleRequest('GET', '/'), new SwooleRequest('GET', '/'));
        } catch (SandboxException $exception) {
            $failure = $exception;
        }

        self::assertInstanceOf(SandboxException::class, $failure);
        self::assertCount(1, $handler->received, 'no request is served with the state of another');
        self::assertSame(['ok'], SwooleServer::$last?->responses[0]->sent, 'the answer of the request itself stands');
    }

    /** Answers the requests with these bodies, one after the other. */
    private function bodies(string ...$bodies): CallbackHandler
    {
        return new CallbackHandler(static function () use (&$bodies): Response {
            return new Response(200, '', [], Stream::fromString((string) array_shift($bodies)));
        });
    }

    /** @return list<list<string>> */
    private function sent(): array
    {
        return array_map(static fn(SwooleResponse $response): array => $response->sent, SwooleServer::$last->responses ?? []);
    }

    /** @return list<mixed> the failures that reached the logger */
    private function logged(): array
    {
        return array_map(static fn(array $record): mixed => $record['context']['exception'] ?? null, $this->logger->recordsAt(LogLevel::ERROR));
    }

    private function assertGeneric500(SwooleResponse $response): void
    {
        self::assertSame(500, $response->status);
        self::assertSame(['Content-Type' => ['application/json']], $response->headers);
        self::assertSame(['{"error":"Internal Server Error"}'], $response->sent);
    }

    private function serve(CallbackHandler $handler, SwooleRequest ...$requests): SwooleServer
    {
        SwooleServer::$last = null;
        SwooleServer::$pending = array_values($requests);
        $this->driver->serve($handler);

        return SwooleServer::$last ?? self::fail('The driver started no server.');
    }
}
