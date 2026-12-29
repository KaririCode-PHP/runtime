<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

/**
 * Records what HttpMessageFactory hands to the SAPI while a test records:
 * tests/Fixture/sapi_functions.php routes the factory's header(),
 * header_remove(), headers_sent() and http_response_code() here, since the
 * CLI SAPI keeps no header list to inspect. Outside recording, the real
 * functions run.
 */
final class SapiHeaders
{
    public static bool $recording = false;

    public static bool $sent = false;

    /** @var list<array{string, bool, int}> header line, replace flag, status code */
    public static array $headers = [];

    /** @var list<string> names given to header_remove() */
    public static array $removals = [];

    public static int $status = 200;

    public static function record(bool $alreadySent = false): void
    {
        self::$recording = true;
        self::$sent = $alreadySent;
        self::$headers = [];
        self::$removals = [];
        self::$status = 200;
    }

    public static function stop(): void
    {
        self::$recording = false;
    }
}
