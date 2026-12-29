<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The PHP-FPM driver under PHP's built-in server with an error handler
 * (ADR-009): run() installs it before serving, so a PHP warning becomes an
 * exception the request bracket answers, and each failed request is
 * reported once, through the handler, under the request's ID.
 */
final class ErrorHandlerServerTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    private static string $reports = '';

    public static function setUpBeforeClass(): void
    {
        $probe = @stream_socket_server('tcp://127.0.0.1:0');

        if ($probe === false) {
            return;
        }

        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        self::$port = (int) substr($name, (int) strrpos($name, ':') + 1);
        self::$reports = (string) tempnam(sys_get_temp_dir(), 'runtime-reports-');

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/Fixture/front-controller-with-error-handler.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            [...getenv(), 'RUNTIME_TEST_REPORTS' => self::$reports],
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

        if (self::$reports !== '' && is_file(self::$reports)) {
            unlink(self::$reports);
        }
    }

    protected function setUp(): void
    {
        if (!is_resource(self::$server)) {
            self::markTestSkipped('Cannot start the PHP built-in server in this environment.');
        }

        file_put_contents(self::$reports, '');
    }

    #[Group('fail-closed')]
    #[Test]
    public function aWarningBecomesAFailedRequestReportedUnderTheRequestId(): void
    {
        $response = $this->get('/warning', 'req-42');

        self::assertSame(500, $response['status']);
        self::assertSame(['X-Correlation-ID: req-42'], $response['ids']);
        self::assertSame('{"error":"Internal Server Error"}', $response['body']);
        self::assertSame(['req-42 ErrorException: file_get_contents(/nonexistent/settings.json): Failed to open stream: No such file or directory'], $this->reports());
    }

    #[Group('fail-closed')]
    #[Test]
    public function aFailedRequestIsReportedOnceAndItsDetailsStayOutOfTheResponse(): void
    {
        $response = $this->get('/boom', 'req-43');

        self::assertSame(500, $response['status']);
        self::assertSame(['X-Correlation-ID: req-43'], $response['ids']);
        self::assertStringNotContainsString('canary', $response['body']);
        self::assertSame(['req-43 LogicException: connection to db.internal refused for user root (canary 7f3a9c)'], $this->reports());
    }

    #[Test]
    public function theHeaderUsesTheReportedIdInsteadOfEchoingTheRequest(): void
    {
        $response = $this->get('/boom', 'invalid id');
        $reports = $this->reports();

        self::assertCount(1, $reports);
        $id = explode(' ', $reports[0], 2)[0];
        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $id);
        self::assertSame(['X-Correlation-ID: ' . $id], $response['ids']);
    }

    #[Test]
    public function aServedRequestReportsNothing(): void
    {
        $response = $this->get('/', 'req-44');

        self::assertSame(200, $response['status']);
        self::assertSame([], $response['ids']);
        self::assertSame('hello', $response['body']);
        self::assertSame([], $this->reports());
    }

    /** @return list<string> */
    private function reports(): array
    {
        return array_values(array_filter(explode("\n", (string) file_get_contents(self::$reports)), static fn(string $line): bool => $line !== ''));
    }

    /**
     * @return array{status: int, body: string, ids: list<string>}
     */
    private function get(string $path, string $requestId): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5, 'header' => 'X-Request-Id: ' . $requestId . "\r\n"]]);
        $body = file_get_contents('http://127.0.0.1:' . self::$port . $path, false, $context);
        $headers = http_get_last_response_headers() ?? [];
        $status = preg_match('#^HTTP/\S+ (\d{3})#', $headers[0] ?? '', $match) === 1 ? (int) $match[1] : 0;

        $ids = array_values(array_filter($headers, static fn(string $line): bool => str_starts_with($line, 'X-Correlation-ID: ')));

        return ['ids' => $ids, 'status' => $status, 'body' => is_string($body) ? $body : ''];
    }
}
