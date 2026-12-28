<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

/**
 * Stands in for Swoole\Http\Request: what the client did not send is null
 * there too, and rawContent() returns false when the body cannot be read.
 */
final class SwooleRequest
{
    /** @var array<string, string>|null */
    public ?array $cookie = null;

    /** @var array<string, string>|null */
    public ?array $get = null;

    /** @var array<string, string>|null */
    public ?array $post = null;

    /** @var array<string, mixed>|null */
    public ?array $files = null;

    /** @var array<string, int|string> */
    public array $server;

    /**
     * @param array<string, string>|null $header
     */
    public function __construct(
        string $method,
        string $path,
        public ?array $header = null,
        private readonly string|false $content = '',
    ) {
        $this->server = ['request_method' => $method, 'request_uri' => $path, 'remote_addr' => '192.0.2.7'];
    }

    public function rawContent(): string|false
    {
        return $this->content;
    }
}
