<?php

declare(strict_types=1);

// Front controller served by `php -S` in ErrorHandlerServerTest: the PHP-FPM
// driver with an error handler, which run() installs (ADR-009).

use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Runtime;
use KaririCode\Runtime\Tests\Fixture\CallbackHandler;
use KaririCode\Runtime\Tests\Fixture\FileErrorHandler;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use KaririCode\Http\Core\Message\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

ini_set('display_errors', '0');

$handler = new CallbackHandler(static fn(ServerRequestInterface $request): ResponseInterface => match ($request->getUri()->getPath()) {
    '/warning' => new Response(200, '', [], \KaririCode\Http\Core\Message\Stream::fromString((string) file_get_contents('/nonexistent/settings.json'))),
    '/boom' => throw new LogicException('connection to db.internal refused for user root (canary 7f3a9c)'),
    default => new Response(200, '', [], \KaririCode\Http\Core\Message\Stream::fromString('hello')),
});

$reports = getenv('RUNTIME_TEST_REPORTS');

Runtime::boot(new WorkerConfig(DriverType::PhpFpm))
    ->useErrorHandler(new FileErrorHandler(is_string($reports) ? $reports : sys_get_temp_dir() . '/runtime-reports.log'))
    ->run($handler);
