<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end emission through a real SAPI (PHP's built-in server), where
 * header() is live — unlike the CLI SAPI used by the unit suite.
 */
final class CliServerTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        $probe = @stream_socket_server('tcp://127.0.0.1:0');

        if ($probe === false) {
            return;
        }

        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        self::$port = (int) substr($name, (int) strrpos($name, ':') + 1);

        $process = proc_open(
            [PHP_BINARY, '-d', 'output_buffering=0', '-d', 'display_errors=0', '-S', '127.0.0.1:' . self::$port, __DIR__ . '/Fixture/front-controller.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );

        if (!is_resource($process)) {
            return;
        }

        self::$server = $process;

        for ($attempt = 0; $attempt < 50; ++$attempt) {
            $connection = @fsockopen('127.0.0.1', self::$port, $errorCode, $errorMessage, 0.1);

            if (is_resource($connection)) {
                fclose($connection);

                return;
            }

            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }

        self::$server = null;
    }

    protected function setUp(): void
    {
        if (!is_resource(self::$server)) {
            self::markTestSkipped('Cannot start the PHP built-in server in this environment.');
        }
    }

    #[Test]
    public function acceptedWithLocationKeepsItsStatus(): void
    {
        // Regression: v4.0.4 answered 302 Found — PHP rewrites the status when
        // a Location header is sent unless 201/3xx is already set.
        $response = $this->get('/accepted');

        self::assertSame(202, $response['status']);
        self::assertContains('Location: /jobs/1', $response['headers']);
    }

    #[Test]
    public function everyCookieIsEmitted(): void
    {
        $cookies = array_values(array_filter(
            $this->get('/cookies')['headers'],
            static fn(string $header): bool => str_starts_with($header, 'Set-Cookie:'),
        ));

        self::assertSame(['Set-Cookie: a=1; Path=/', 'Set-Cookie: b=2; Path=/'], $cookies);
    }

    #[Test]
    public function strayOutputDoesNotCorruptStatusOrHeaders(): void
    {
        $response = $this->get('/stray');

        self::assertSame(201, $response['status']);
        self::assertContains('X-Kind: clean', $response['headers']);
        self::assertSame('body', $response['body']);
    }

    #[Test]
    public function largeBodyIsStreamedIntact(): void
    {
        $response = $this->get('/large');

        self::assertSame(200, $response['status']);
        self::assertSame(md5(str_repeat('0123456789abcdef', 65536)), md5($response['body']));
    }

    #[Group('fail-closed')]
    #[Test]
    public function failureAnswersGeneric500WithoutDetails(): void
    {
        $response = $this->get('/boom');

        self::assertSame(500, $response['status']);
        self::assertSame('{"error":"Internal Server Error"}', $response['body']);
    }

    #[Group('fail-closed')]
    #[Test]
    public function aBodyThatFailsWhileItIsSentLeavesNothingInTheGeneric500(): void
    {
        $response = $this->get('/buffered/broken-body');

        self::assertSame(500, $response['status']);
        self::assertSame('{"error":"Internal Server Error"}', $response['body']);
        self::assertSame([], preg_grep('/\A(Set-Cookie|Cache-Control|Content-Length):/i', $response['headers']));
        self::assertContains('X-Frame-Options: DENY', $response['headers'], 'what the front controller set itself stays');
    }

    #[Test]
    public function aBodyThatFailsAfterItsFirstBytesLeftIsCut(): void
    {
        $response = $this->get('/broken-body');

        self::assertSame(200, $response['status']);
        self::assertSame('first row;', $response['body']);
    }

    #[Test]
    public function aBufferThatCannotBeRemovedDoesNotHoldUpTheResponse(): void
    {
        $response = $this->get('/fixed-buffer');

        self::assertSame(200, $response['status']);
        self::assertSame('stray hello', $response['body']);
    }

    #[Group('fail-closed')]
    #[RequiresPhpExtension('zlib')]
    #[Test]
    public function aFailureAfterTheApplicationFlushedItsOwnCompressionCanStillBeRead(): void
    {
        $response = $this->get('/buffered/gzip-then-fails', "Accept-Encoding: gzip\r\n");

        self::assertSame(500, $response['status']);
        self::assertContains('Content-Encoding: gzip', $response['headers']);
        self::assertSame('page{"error":"Internal Server Error"}', gzdecode($response['body']));
    }

    /**
     * @return array{status: int, headers: list<string>, body: string}
     */
    private function get(string $path, string $header = ''): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5, 'header' => $header]]);
        $body = file_get_contents('http://127.0.0.1:' . self::$port . $path, false, $context);
        $headers = http_get_last_response_headers() ?? [];
        $status = preg_match('#^HTTP/\S+ (\d{3})#', $headers[0] ?? '', $match) === 1 ? (int) $match[1] : 0;

        return ['status' => $status, 'headers' => $headers, 'body' => is_string($body) ? $body : ''];
    }
}
