<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

/**
 * Stands in for Swoole\Http\Response, which keeps the status and the
 * headers until end() sends them; a header set twice keeps the last value.
 */
final class SwooleResponse
{
    public int $status = 200;

    public string $reason = '';

    /** @var array<string, string|list<string>> */
    public array $headers = [];

    /** @var list<string> the content of each end() call: one for each request */
    public array $sent = [];

    public function status(int $code, string $reason = ''): bool
    {
        $this->status = $code;
        $this->reason = $reason;

        return true;
    }

    /**
     * @param string|list<string> $value
     */
    public function header(string $key, string|array $value): bool
    {
        $this->headers[$key] = $value;

        return true;
    }

    public function end(string $content = ''): bool
    {
        $this->sent[] = $content;

        return true;
    }
}
