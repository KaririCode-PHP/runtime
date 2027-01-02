<?php

declare(strict_types=1);

use KaririCode\Runtime\Tests\Fixture\SwooleRequest;
use KaririCode\Runtime\Tests\Fixture\SwooleResponse;
use KaririCode\Runtime\Tests\Fixture\SwooleServer;

// Test polyfill for the classes of ext-swoole: SwooleDriver runs against
// the stand-ins where neither extension is loaded. The driver still says
// that it is not available, because it asks for the extension itself.

if (!extension_loaded('swoole') && !extension_loaded('openswoole')) {
    define('SWOOLE_BASE', 1);
    define('SWOOLE_SOCK_TCP', 1);
    define('SWOOLE_SOCK_TCP6', 3);

    class_alias(SwooleServer::class, 'Swoole\Http\Server');
    class_alias(SwooleRequest::class, 'Swoole\Http\Request');
    class_alias(SwooleResponse::class, 'Swoole\Http\Response');

    function swoole_last_error(): int
    {
        return SwooleResponse::$lastError;
    }
}
