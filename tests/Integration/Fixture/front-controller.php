<?php

declare(strict_types=1);

// Front controller served by `php -S` in CliServerTest: a real
// request-per-execution SAPI exercising the PHP-FPM driver end to end.

use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Runtime;
use KaririCode\Runtime\Tests\Fixture\BrokenBody;
use KaririCode\Runtime\Tests\Fixture\CallbackHandler;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use KaririCode\Http\Core\Message\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

if (is_string($_SERVER['REQUEST_URI'] ?? null) && str_starts_with($_SERVER['REQUEST_URI'], '/buffered/')) {
    ob_start(null, 4096); // the buffer PHP opens itself with output_buffering = 4096, as in php.ini-production
}

header('X-Frame-Options: DENY'); // set by the front controller itself, for every response

$broken = static fn(): ResponseInterface => new Response(200, '', ['Set-Cookie' => ['sid=abc'], 'Cache-Control' => 'public, max-age=86400', 'Content-Length' => '1000'], new BrokenBody('first row;'));

$handler = new CallbackHandler(static fn(ServerRequestInterface $request): ResponseInterface => match ($request->getUri()->getPath()) {
    '/buffered/broken-body' => $broken(),
    '/broken-body' => $broken()->withoutHeader('Content-Length'),
    '/fixed-buffer' => (static function (): ResponseInterface {
        ob_start(static fn(string $output): string => $output, 0, 0); // PHP lets nobody remove, clean or flush it
        echo 'stray ';

        return new Response(200, '', [], \KaririCode\Http\Core\Message\Stream::fromString('hello'));
    })(),
    '/buffered/gzip-then-fails' => (static function (): never {
        ob_start('ob_gzhandler');
        echo 'page';
        ob_flush(); // from now on PHP keeps the buffer, and its header is set

        throw new LogicException('the page failed');
    })(),
    '/accepted' => new Response(202, '', ['Location' => '/jobs/1'], \KaririCode\Http\Core\Message\Stream::fromString('queued')),
    '/cookies' => new Response(200, '', ['Set-Cookie' => ['a=1; Path=/', 'b=2; Path=/']], \KaririCode\Http\Core\Message\Stream::fromString('two cookies')),
    '/stray' => (static function (): ResponseInterface {
        echo 'STRAY';

        return new Response(201, '', ['X-Kind' => 'clean'], \KaririCode\Http\Core\Message\Stream::fromString('body'));
    })(),
    '/large' => new Response(200, '', ['Content-Type' => 'application/octet-stream'], \KaririCode\Http\Core\Message\Stream::fromString(str_repeat('0123456789abcdef', 65536))),
    '/boom' => throw new LogicException('connection to db.internal refused for user root (canary 7f3a9c)'),
    default => new Response(200, '', [], \KaririCode\Http\Core\Message\Stream::fromString('hello')),
});

Runtime::boot(new WorkerConfig(DriverType::PhpFpm))->run($handler);
