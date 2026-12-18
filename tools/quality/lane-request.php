<?php

declare(strict_types=1);

/*
 * Instruction lane runtime-request (KaririCode Specification 4.8.1 §13.4,
 * ADR-011): the work the runtime adds to each request a long-running
 * worker serves, the way the Swoole driver serves it. Devkit passes the
 * number of passes in $argv[1] and counts the instructions of one steady
 * pass. A pass serves 100 requests: each turns the arrays of a native
 * request into a PSR-7 request, runs in a RequestCycle with four sandboxed
 * services and two lifecycle hooks, answers with a small JSON response and
 * reads its status, headers and body back as the driver writes them.
 */

use KaririCode\Http\Core\Factory\HttpFactory;
use KaririCode\Runtime\Contract\Sandboxable;
use KaririCode\Runtime\Contract\WorkerLifecycleHook;
use KaririCode\Runtime\Core\Http\HttpMessageFactory;
use KaririCode\Runtime\Core\Lifecycle\RequestCycle;
use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Core\Sandbox\SandboxSnapshot;
use KaririCode\Runtime\Enum\WorkerEvent;
use Psr\Http\Message\ServerRequestInterface;

require __DIR__ . '/../../vendor/autoload.php';

const LANE_REQUESTS = 100;

final class LaneService implements Sandboxable
{
    /** @var array<string, mixed> */
    public array $state = ['user' => null, 'locale' => 'en'];

    public function __construct(private readonly string $id) {}

    public function snapshot(): SandboxSnapshot
    {
        return SandboxSnapshot::capture($this->id, $this->state);
    }

    public function restore(SandboxSnapshot $snapshot): void
    {
        $this->state = $snapshot->state;
    }
}

final class LaneHook implements WorkerLifecycleHook
{
    public int $events = 0;

    public function onWorkerEvent(WorkerEvent $event): void
    {
        ++$this->events;
    }
}

$sandbox = new RequestSandbox();
$services = [];

foreach (['tenant', 'auth', 'locale', 'cache'] as $id) {
    $services[$id] = new LaneService($id);
    $sandbox->register($id, $services[$id]);
}

$lifecycle = new WorkerLifecycle();
$hooks = [new LaneHook(), new LaneHook()];

foreach ($hooks as $hook) {
    $lifecycle->addHook($hook);
}

$cycle = new RequestCycle(sandbox: $sandbox, lifecycle: $lifecycle);
$messages = new HttpMessageFactory();
$psr17 = new HttpFactory();

$handle = static function (ServerRequestInterface $request) use ($psr17, $services): Psr\Http\Message\ResponseInterface {
    $services['auth']->state['user'] = $request->getQueryParams()['user'] ?? 'anonymous';

    return $psr17->createResponse(200)
        ->withHeader('Content-Type', 'application/json')
        ->withHeader('Cache-Control', 'no-store')
        ->withBody($psr17->createStream('{"order":' . $request->getAttribute('order', 7) . ',"status":"paid"}'));
};

$passes = max(1, (int) ($argv[1] ?? 1));
$bytes = 0;

for ($pass = 0; $pass < $passes; ++$pass) {
    $bytes = 0;

    for ($request = 0; $request < LANE_REQUESTS; ++$request) {
        $cycle->run(
            static function () use ($messages, $handle, $request, &$bytes): void {
                $psrRequest = $messages->fromSwoole(
                    server: ['request_method' => 'GET', 'request_uri' => '/orders/7', 'query_string' => 'user=u' . $request, 'server_protocol' => 'HTTP/1.1', 'remote_addr' => '10.0.0.' . ($request % 250)],
                    headers: ['host' => 'api.example.com', 'accept' => 'application/json', 'user-agent' => 'lane/1.0', 'x-request-id' => 'r-' . $request],
                    cookies: ['session' => 's' . $request],
                    query: ['user' => 'u' . $request],
                    parsedBody: null,
                    files: [],
                    body: '',
                );
                $response = $handle($psrRequest);
                $bytes += strlen($response->getStatusCode() . $response->getReasonPhrase());

                foreach ($response->getHeaders() as $name => $values) {
                    $bytes += strlen((string) $name) + strlen(implode(', ', $values));
                }

                $body = $response->getBody();
                $body->rewind();
                $bytes += strlen($body->getContents());
            },
            static function (): void {
                throw new LogicException('A lane request failed.');
            },
        );
    }
}

$events = $hooks[0]->events + $hooks[1]->events;

if ($cycle->requestsHandled !== $passes * LANE_REQUESTS || $cycle->requestsFailed !== 0 || $events !== $passes * LANE_REQUESTS * 4 || $bytes < LANE_REQUESTS * 60) {
    fwrite(STDERR, "runtime-request: a lane total is off\n");
    exit(1);
}
