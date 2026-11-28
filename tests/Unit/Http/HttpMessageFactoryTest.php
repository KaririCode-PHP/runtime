<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Http;

use KaririCode\Runtime\Http\HttpMessageFactory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UploadedFileInterface;

final class HttpMessageFactoryTest extends TestCase
{
    private HttpMessageFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new HttpMessageFactory();
    }

    public function testSwooleRequestGetsServerParamsInSuperglobalShape(): void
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

    public function testFailedUploadBecomesAnUploadedFileInsteadOfA500(): void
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

    public function testNestedPerFileUploadLayoutIsNormalised(): void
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

    public function testGenericErrorResponsesDoNotCarryDetails(): void
    {
        $error = $this->factory->serverErrorResponse();
        self::assertSame(500, $error->getStatusCode());
        self::assertSame('application/json', $error->getHeaderLine('Content-Type'));
        self::assertSame('{"error":"Internal Server Error"}', (string) $error->getBody());

        self::assertSame(400, $this->factory->badRequestResponse()->getStatusCode());
    }

    public function testEmitStreamsTheWholeBody(): void
    {
        $body = str_repeat('0123456789', 5000);

        ob_start();
        $this->factory->fromGlobals();
        $this->factory->emit(new Response(200, ['Content-Type' => 'text/plain'], $body));
        $output = (string) ob_get_clean();

        self::assertSame($body, $output);
    }

    public function testEmitDiscardsOnlyBuffersOpenedByTheApplication(): void
    {
        ob_start();
        $this->factory->fromGlobals();

        ob_start();
        echo 'stray debug output';
        $this->factory->emit(new Response(200, [], 'clean body'));

        self::assertSame('clean body', (string) ob_get_clean());
    }

    public function testEmitServerErrorWritesTheGenericBody(): void
    {
        ob_start();
        $this->factory->fromGlobals();
        $this->factory->emitServerError();

        self::assertSame('{"error":"Internal Server Error"}', (string) ob_get_clean());
    }
}
