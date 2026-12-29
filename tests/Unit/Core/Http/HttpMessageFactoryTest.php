<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Core\Http;

use KaririCode\Runtime\Core\Http\HttpMessageFactory;
use KaririCode\Runtime\Tests\Fixture\BrokenBody;
use KaririCode\Runtime\Tests\Fixture\SapiHeaders;
use KaririCode\Http\Core\Message\Response;
use KaririCode\Http\Core\Message\Stream;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

final class HttpMessageFactoryTest extends TestCase
{
    private HttpMessageFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new HttpMessageFactory();
    }

    #[Test]
    public function onlyContractSafeIncidentIdsReachTheServerErrorHeader(): void
    {
        foreach ([null, '', 'two words', "req\r\nX-Foo: bad", "req\n", str_repeat('a', 129)] as $invalid) {
            self::assertFalse($this->factory->serverErrorResponse($invalid)->hasHeader('X-Correlation-ID'));
        }
        foreach (['0', 'id.A_b-1', str_repeat('a', 128)] as $safe) {
            $response = $this->factory->serverErrorResponse($safe);
            self::assertSame([$safe], $response->getHeader('X-Correlation-ID'));
            self::assertSame('{"error":"Internal Server Error"}', (string) $response->getBody());
        }
    }

    #[Test]
    public function swooleKeepsTheOriginalQueryAndSeparateParsedData(): void
    {
        $request = $this->factory->fromSwoole(
            server: ['request_uri' => '/a?tag=x%20y', 'query_string' => 'ignored=1'],
            headers: ['host' => 'example.org:8123', 'authorization' => 'Bearer demo'],
            cookies: [],
            query: ['tag' => 'x y'],
            parsedBody: ['count' => 2],
            files: [],
            body: 'count=2',
        );

        self::assertSame('/a?tag=x%20y', $request->getRequestTarget());
        self::assertSame('example.org:8123', $request->getHeaderLine('Host'));
        self::assertSame('Bearer demo', $request->getHeaderLine('Authorization'));
        self::assertSame(['tag' => 'x y'], $request->getQueryParams());
        self::assertSame(['count' => 2], $request->getParsedBody());
    }

    #[Test]
    public function swooleRequestGetsServerParamsInSuperglobalShape(): void
    {
        // Regression: v4.0.4 passed Swoole's lowercase keys through, so
        // getServerParams()['REMOTE_ADDR'] was null for every middleware.
        $request = $this->factory->fromSwoole(
            server: [
                'request_method' => 'POST',
                'request_uri' => '/orders',
                'query_string' => 'page=2',
                'server_protocol' => 'HTTP/2',
                'server_port' => 9501,
                'remote_addr' => '203.0.113.7',
            ],
            headers: ['host' => 'api.example.com', 'content-type' => 'application/json', 'x-request-id' => 'abc'],
            cookies: ['session' => 's1'],
            query: ['page' => '2'],
            parsedBody: null,
            files: [],
            body: '{"sku":42}',
        );

        $server = $request->getServerParams();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('203.0.113.7', $server['REMOTE_ADDR']);
        self::assertSame('POST', $server['REQUEST_METHOD']);
        self::assertSame('application/json', $server['CONTENT_TYPE']);
        self::assertSame('abc', $server['HTTP_X_REQUEST_ID']);
        self::assertSame('api.example.com', $request->getUri()->getHost());
        self::assertSame('/orders', $request->getUri()->getPath());
        self::assertSame('page=2', $request->getUri()->getQuery());
        self::assertSame('2', $request->getProtocolVersion());
        self::assertSame(['session' => 's1'], $request->getCookieParams());
        self::assertSame('{"sku":42}', (string) $request->getBody());
    }

    #[Group('fail-closed')]
    #[Test]
    public function aRequestHeaderNeverReplacesTheClientAddress(): void
    {
        $request = $this->factory->fromSwoole(
            server: ['request_method' => 'GET', 'request_uri' => '/', 'remote_addr' => '203.0.113.7'],
            headers: ['host' => 'api.example.com', 'x-forwarded-for' => '10.0.0.1', 'remote-addr' => '127.0.0.1', 'remote_addr' => '127.0.0.1'],
            cookies: [],
            query: [],
            parsedBody: null,
            files: [],
            body: '',
        );

        self::assertSame('203.0.113.7', $request->getServerParams()['REMOTE_ADDR']);
        self::assertSame('10.0.0.1', $request->getHeaderLine('X-Forwarded-For'));
    }

    #[Test]
    public function failedUploadBecomesAnUploadedFileInsteadOfA500(): void
    {
        // Regression: v4.0.4 opened '' as a stream and failed the whole request.
        $request = $this->factory->fromSwoole(
            server: ['request_method' => 'POST', 'request_uri' => '/upload'],
            headers: ['host' => 'localhost'],
            cookies: [],
            query: [],
            parsedBody: [],
            files: ['avatar' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0]],
            body: '',
        );

        $avatar = $request->getUploadedFiles()['avatar'];
        self::assertInstanceOf(UploadedFileInterface::class, $avatar);
        self::assertSame(UPLOAD_ERR_NO_FILE, $avatar->getError());
    }

    #[Test]
    public function nestedPerFileUploadLayoutIsNormalised(): void
    {
        // Regression: v4.0.4 skipped entries without a top-level tmp_name.
        $tmp = tempnam(sys_get_temp_dir(), 'kc');
        self::assertIsString($tmp);
        file_put_contents($tmp, 'pdf-bytes');

        try {
            $request = $this->factory->fromSwoole(
                server: ['request_method' => 'POST', 'request_uri' => '/docs'],
                headers: ['host' => 'localhost'],
                cookies: [],
                query: [],
                parsedBody: [],
                files: ['docs' => [0 => ['name' => 'a.pdf', 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => 9]]],
                body: '',
            );

            $docs = $request->getUploadedFiles()['docs'];
            self::assertIsArray($docs);
            self::assertInstanceOf(UploadedFileInterface::class, $docs[0]);
            self::assertSame('a.pdf', $docs[0]->getClientFilename());
            self::assertSame('pdf-bytes', (string) $docs[0]->getStream());
        } finally {
            @unlink($tmp);
        }
    }

    #[Test]
    public function genericErrorResponsesDoNotCarryDetails(): void
    {
        $error = $this->factory->serverErrorResponse();
        self::assertSame(500, $error->getStatusCode());
        self::assertSame('application/json', $error->getHeaderLine('Content-Type'));
        self::assertSame('{"error":"Internal Server Error"}', (string) $error->getBody());

        self::assertSame(400, $this->factory->badRequestResponse()->getStatusCode());
    }

    #[Test]
    public function emitStreamsTheWholeBody(): void
    {
        $body = str_repeat('0123456789', 5000);

        ob_start();
        $this->factory->fromGlobals();
        $this->factory->emit(new Response(200, '', ['Content-Type' => 'text/plain'], Stream::fromString($body)));
        $output = (string) ob_get_clean();

        self::assertSame($body, $output);
    }

    #[Test]
    public function emitDiscardsOnlyBuffersOpenedByTheApplication(): void
    {
        ob_start();
        $this->factory->fromGlobals();

        ob_start();
        echo 'stray debug output';
        $this->factory->emit(new Response(200, '', [], Stream::fromString('clean body')));

        self::assertSame('clean body', (string) ob_get_clean());
    }

    #[Test]
    public function emitServerErrorWritesTheGenericBody(): void
    {
        ob_start();
        $this->factory->fromGlobals();
        $this->factory->emitServerError();

        self::assertSame('{"error":"Internal Server Error"}', (string) ob_get_clean());
    }

    #[Test]
    public function emitPassesTheStatusToEveryHeaderAndKeepsEveryCookie(): void
    {
        // Regression (E33): header('Location: …') turns the status into 302
        // unless the status travels with it; E27: every Set-Cookie is kept.
        SapiHeaders::record();

        try {
            ob_start();
            $this->factory->fromGlobals();
            $this->factory->emit(new Response(202, '', ['Location' => '/jobs/1', 'Set-Cookie' => ['a=1', 'b=2'], 'X-Trace' => 'abc'], Stream::fromString('queued')));
            $output = (string) ob_get_clean();
        } finally {
            SapiHeaders::stop();
        }

        self::assertSame('queued', $output);
        self::assertSame(
            [
                ['Location: /jobs/1', true, 202],
                ['Set-Cookie: a=1', false, 202],
                ['Set-Cookie: b=2', false, 202],
                ['X-Trace: abc', true, 202],
            ],
            SapiHeaders::$headers,
        );
        self::assertSame(202, SapiHeaders::$status);
    }

    #[Test]
    public function emitAfterHeadersWereSentWritesOnlyTheBody(): void
    {
        SapiHeaders::record(alreadySent: true);

        try {
            ob_start();
            $this->factory->fromGlobals();
            $this->factory->emit(new Response(201, '', ['Location' => '/items/7'], Stream::fromString('created')));
            $output = (string) ob_get_clean();
        } finally {
            SapiHeaders::stop();
        }

        self::assertSame('created', $output);
        self::assertSame([], SapiHeaders::$headers);
        self::assertSame(200, SapiHeaders::$status);
    }

    #[Group('fail-closed')]
    #[Test]
    public function strayOutputAfterFromGlobalsIsDiscardedByEmit(): void
    {
        ob_start();
        $this->factory->fromGlobals();
        echo 'Notice: stray output from the application';
        $this->factory->emit(new Response(200, '', [], Stream::fromString('body')));

        self::assertSame('body', (string) ob_get_clean());
    }

    #[Group('fail-closed')]
    #[Test]
    public function emitServerErrorAfterHeadersWereSentDropsTheApplicationsBuffers(): void
    {
        SapiHeaders::record(alreadySent: true);

        try {
            ob_start();
            $level = ob_get_level();
            $this->factory->fromGlobals();
            echo 'half a page';
            $this->factory->emitServerError();
            $closed = ob_get_level() === $level;
            $output = (string) ob_get_clean();
        } finally {
            SapiHeaders::stop();
        }

        self::assertTrue($closed, 'the buffer the application opened is gone');
        self::assertSame('', $output, 'appending a JSON body to a response on the wire would corrupt it');
    }

    #[Group('fail-closed')]
    #[Test]
    public function nothingOfAResponseThatFailsWhileItIsSentReachesTheGeneric500(): void
    {
        SapiHeaders::record();
        $failure = null;

        try {
            ob_start(); // the buffer PHP opens itself with output_buffering = 4096
            \KaririCode\Runtime\Core\Http\header('X-Frame-Options: DENY'); // set by the front controller itself
            $this->factory->fromGlobals();

            try {
                $this->factory->emit(new Response(200, '', ['Set-Cookie' => ['sid=abc'], 'Cache-Control' => 'public', 'Content-Length' => '1000'], new BrokenBody('first row;')));
            } catch (RuntimeException $exception) {
                $failure = $exception;
                $this->factory->emitServerError();
            }

            $output = (string) ob_get_clean();
        } finally {
            SapiHeaders::stop();
        }

        self::assertSame('the stream failed', $failure?->getMessage());
        self::assertSame('{"error":"Internal Server Error"}', $output);
        self::assertSame([['X-Frame-Options: DENY', true, 0], ['Content-Type: application/json', true, 500]], SapiHeaders::$headers);
        self::assertSame(500, SapiHeaders::$status);
    }

    #[Test]
    public function aBodyThatFailsAfterOutputLeftRemovesNoHeaders(): void
    {
        SapiHeaders::record(alreadySent: true);
        $failure = null;

        try {
            ob_start();
            $this->factory->fromGlobals();

            try {
                $this->factory->emit(new Response(200, '', ['Cache-Control' => 'public'], new BrokenBody('first row;')));
            } catch (RuntimeException $exception) {
                $failure = $exception;
            }

            $output = (string) ob_get_clean();
        } finally {
            SapiHeaders::stop();
        }

        self::assertSame('the stream failed', $failure?->getMessage());
        self::assertSame('first row;', $output);
        self::assertSame([], SapiHeaders::$removals, 'PHP warns about a header removed after the headers were sent');
    }

    #[Test]
    public function aBufferThatPhpDoesNotCleanKeepsWhatItHolds(): void
    {
        SapiHeaders::record();
        error_clear_last();

        try {
            ob_start(static fn(string $output): string => $output, 0, PHP_OUTPUT_HANDLER_REMOVABLE);
            echo 'before the request ';
            $this->factory->fromGlobals();
            $this->factory->emitServerError();
            $output = (string) ob_get_clean();
        } finally {
            SapiHeaders::stop();
        }

        self::assertSame('before the request {"error":"Internal Server Error"}', $output);
        self::assertNull(error_get_last(), 'ob_clean() on such a buffer raises a notice');
    }

    #[Test]
    public function emitRewindsASeekableBody(): void
    {
        $body = Stream::fromString('from the start');
        $body->seek(0, SEEK_END);

        ob_start();
        $this->factory->fromGlobals();
        $this->factory->emit(new Response(200, '', [], $body));

        self::assertSame('from the start', (string) ob_get_clean());
    }

    #[Test]
    public function emitWritesABodyThatCannotBeReadThroughItsStringForm(): void
    {
        $body = self::createStub(StreamInterface::class);
        $body->method('isSeekable')->willReturn(false);
        $body->method('isReadable')->willReturn(false);
        $body->method('eof')->willReturn(false);
        $body->method('read')->willThrowException(new RuntimeException('the stream is not readable'));
        $body->method('__toString')->willReturn('rendered');

        ob_start();
        $this->factory->fromGlobals();
        $this->factory->emit(new Response(200, '', [], $body));

        self::assertSame('rendered', (string) ob_get_clean());
    }

    #[Test]
    public function emitStopsWhenAStreamReadsNothingBeforeItsEnd(): void
    {
        $body = self::createStub(StreamInterface::class);
        $body->method('isSeekable')->willReturn(false);
        $body->method('isReadable')->willReturn(true);
        $body->method('eof')->willReturn(false);
        $body->method('read')->willReturn('');

        ob_start();
        $this->factory->fromGlobals();
        $this->factory->emit(new Response(200, '', [], $body));

        self::assertSame('', (string) ob_get_clean());
    }
}
