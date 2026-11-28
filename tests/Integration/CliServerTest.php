<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Integration;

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
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/Fixture/front-controller.php'],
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
            $this->markTestSkipped('Cannot start the PHP built-in server in this environment.');
        }
    }

    public function testAcceptedWithLocationKeepsItsStatus(): void
    {
        // Regression: v4.0.4 answered 302 Found — PHP rewrites the status when
        // a Location header is sent unless 201/3xx is already set.
        $response = $this->get('/accepted');

        $this->assertSame(202, $response['status']);
        $this->assertContains('Location: /jobs/1', $response['headers']);
    }

    public function testEveryCookieIsEmitted(): void
    {
        $cookies = array_values(array_filter(
            $this->get('/cookies')['headers'],
            static fn (string $header): bool => str_starts_with($header, 'Set-Cookie:'),
        ));

        $this->assertSame(['Set-Cookie: a=1; Path=/', 'Set-Cookie: b=2; Path=/'], $cookies);
    }

    public function testStrayOutputDoesNotCorruptStatusOrHeaders(): void
    {
        $response = $this->get('/stray');

        $this->assertSame(201, $response['status']);
        $this->assertContains('X-Kind: clean', $response['headers']);
        $this->assertSame('body', $response['body']);
    }

    public function testLargeBodyIsStreamedIntact(): void
    {
        $response = $this->get('/large');

        $this->assertSame(200, $response['status']);
        $this->assertSame(md5(str_repeat('0123456789abcdef', 65536)), md5($response['body']));
    }

    public function testFailureAnswersGeneric500WithoutDetails(): void
    {
        $response = $this->get('/boom');

        $this->assertSame(500, $response['status']);
        $this->assertSame('{"error":"Internal Server Error"}', $response['body']);
    }

    /**
     * @return array{status: int, headers: list<string>, body: string}
     */
    private function get(string $path): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5]]);
        $body = file_get_contents('http://127.0.0.1:' . self::$port . $path, false, $context);
        $headers = http_get_last_response_headers() ?? [];
        $status = preg_match('#^HTTP/\S+ (\d{3})#', $headers[0] ?? '', $match) === 1 ? (int) $match[1] : 0;

        return ['status' => $status, 'headers' => $headers, 'body' => is_string($body) ? $body : ''];
    }
}
