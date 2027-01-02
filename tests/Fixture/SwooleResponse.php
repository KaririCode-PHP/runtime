<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

/**
 * Stands in for Swoole\Http\Response, which keeps the status and the
 * headers until end() sends them; a header set twice keeps the last value.
 *
 * end() returns false when the client has left and when the content is
 * larger than the limit of the server, and the code of the last error says
 * which (Swoole 6.3 and OpenSwoole 25.2, measured).
 */
final class SwooleResponse
{
    public const int SESSION_CLOSED = 1004;

    public const int DATA_TOO_LARGE = 1203;

    /** What swoole_last_error() returns. */
    public static int $lastError = 0;

    /** The largest content that end() sends, or null without a limit. */
    public static ?int $limit = null;

    public static bool $clientLeft = false;

    /** Whether a response is still open after a refusal: false in the servers that were measured. */
    public static bool $openAfterRefusal = false;

    private bool $ended = false;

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

    public function isWritable(): bool
    {
        return !$this->ended;
    }

    public function end(string $content = ''): bool
    {
        if (self::$clientLeft) {
            $this->ended = true;
            self::$lastError = self::SESSION_CLOSED;

            return false;
        }

        if (self::$limit !== null && strlen($content) > self::$limit) {
            $this->ended = !self::$openAfterRefusal;
            self::$lastError = self::DATA_TOO_LARGE;

            return false;
        }

        $this->ended = true;
        $this->sent[] = $content;

        return true;
    }

    public static function reset(): void
    {
        self::$lastError = 0;
        self::$limit = null;
        self::$clientLeft = false;
        self::$openAfterRefusal = false;
    }
}
