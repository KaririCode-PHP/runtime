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
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('203.0.113.7', $server['REMOTE_ADDR']);
        $this->assertSame('POST', $server['REQUEST_METHOD']);
        $this->assertSame('application/json', $server['CONTENT_TYPE']);
        $this->assertSame('abc', $server['HTTP_X_REQUEST_ID']);
        $this->assertSame('api.example.com', $request->getUri()->getHost());
        $this->assertSame('/orders', $request->getUri()->getPath());
        $this->assertSame('page=2', $request->getUri()->getQuery());
        $this->assertSame('2', $request->getProtocolVersion());
        $this->assertSame(['session' => 's1'], $request->getCookieParams());
        $this->assertSame('{"sku":42}', (string) $request->getBody());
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
        $this->assertInstanceOf(UploadedFileInterface::class, $avatar);
        $this->assertSame(UPLOAD_ERR_NO_FILE, $avatar->getError());
    }

    public function testNestedPerFileUploadLayoutIsNormalised(): void
    {
        // Regression: v4.0.4 skipped entries without a top-level tmp_name.
        $tmp = tempnam(sys_get_temp_dir(), 'kc');
        $this->assertIsString($tmp);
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
            $this->assertIsArray($docs);
            $this->assertInstanceOf(UploadedFileInterface::class, $docs[0]);
            $this->assertSame('a.pdf', $docs[0]->getClientFilename());
            $this->assertSame('pdf-bytes', (string) $docs[0]->getStream());
        } finally {
            @unlink($tmp);
        }
    }

    public function testGenericErrorResponsesDoNotCarryDetails(): void
    {
        $error = $this->factory->serverErrorResponse();
        $this->assertSame(500, $error->getStatusCode());
        $this->assertSame('application/json', $error->getHeaderLine('Content-Type'));
        $this->assertSame('{"error":"Internal Server Error"}', (string) $error->getBody());

        $this->assertSame(400, $this->factory->badRequestResponse()->getStatusCode());
    }

    public function testEmitStreamsTheWholeBody(): void
    {
        $body = str_repeat('0123456789', 5000);

        ob_start();
        $this->factory->fromGlobals();
        $this->factory->emit(new Response(200, ['Content-Type' => 'text/plain'], $body));
        $output = (string) ob_get_clean();

        $this->assertSame($body, $output);
    }

    public function testEmitDiscardsOnlyBuffersOpenedByTheApplication(): void
    {
        ob_start();
        $this->factory->fromGlobals();

        ob_start();
        echo 'stray debug output';
        $this->factory->emit(new Response(200, [], 'clean body'));

        $this->assertSame('clean body', (string) ob_get_clean());
    }

    public function testEmitServerErrorWritesTheGenericBody(): void
    {
        ob_start();
        $this->factory->fromGlobals();
        $this->factory->emitServerError();

        $this->assertSame('{"error":"Internal Server Error"}', (string) ob_get_clean());
    }
}
