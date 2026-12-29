<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

/**
 * Stands in for Swoole\Http\Server where no Swoole extension is loaded;
 * tests/Fixture/swoole_polyfill.php gives it that name. start() plays one
 * worker process: it delivers the requests a test queued, one after the
 * other, and stops. An exception that leaves a callback leaves start(),
 * where the real server would end the worker process.
 */
final class SwooleServer
{
    /** @var list<SwooleRequest> requests the next server delivers */
    public static array $pending = [];

    public static ?self $last = null;

    /** @var array<array-key, mixed> */
    public array $settings = [];

    /** @var list<SwooleResponse> one for each delivered request */
    public array $responses = [];

    /** @var array<string, callable> */
    private array $callbacks = [];

    public function __construct(
        public readonly string $host = '0.0.0.0',
        public readonly int $port = 0,
        public readonly int $mode = SWOOLE_BASE,
        public readonly int $socketType = SWOOLE_SOCK_TCP,
    ) {
        self::$last = $this;
    }

    /**
     * @param array<array-key, mixed> $settings
     */
    public function set(array $settings): bool
    {
        $this->settings = $settings;

        return true;
    }

    public function on(string $event, callable $callback): bool
    {
        $this->callbacks[$event] = $callback;

        return true;
    }

    public function start(): bool
    {
        ($this->callbacks['workerStart'])($this, 0);

        foreach (self::$pending as $request) {
            $response = new SwooleResponse();
            $this->responses[] = $response;
            ($this->callbacks['request'])($request, $response);
        }

        ($this->callbacks['workerStop'])($this, 0);

        return true;
    }
}
