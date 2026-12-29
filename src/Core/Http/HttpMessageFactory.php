<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Core\Http;

use KaririCode\Http\Core\Factory\HttpFactory;
use KaririCode\Http\Core\Message\ServerRequest;
use KaririCode\Http\Core\Message\Stream;
use KaririCode\Http\Core\Message\UploadedFile;
use KaririCode\Runtime\Exception\ConfigurationException;
use KaririCode\Runtime\Exception\MissingDependencyException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Throwable;

// ── HttpMessageFactory ───────────────────────────────────────────────
// PSR-7 boundary of the runtime, built on kariricode/http:
//
//   fromGlobals()   superglobals → ServerRequest   (FrankenPHP, FPM)
//   fromSwoole()    Swoole arrays → ServerRequest  (Swoole)
//   emit()          Response → SAPI (header()/echo)
//   *Response()     generic 400/500 bodies shared by every driver
//
// Upload conversion delegates to UploadedFile::treeFromGlobals(),
// which already normalises both $_FILES layouts and turns failed
// uploads into UploadedFile objects carrying their error code.
//
// Emission follows laminas-httphandlerrunner's SapiEmitter: the status
// is passed to every header() call and set again last, because PHP
// rewrites the status to 302 when a Location header is sent unless the
// code is already 201/3xx (php.net header()), which would turn
// "202 Accepted + Location" into a redirect. Bodies stream in chunks so
// a large download never materialises in worker memory.
//
// Failures never leak details: the 500 body is a fixed JSON document;
// the exception goes to PSR-3 (CWE-209, OWASP A05:2021). While PHP still
// holds the output, a response that fails as it is sent leaves nothing
// in that 500: emit() takes its headers back by name, because
// header_remove() without a name would also take what the front
// controller set itself (security headers), and emitServerError()
// empties PHP's buffer.
// ─────────────────────────────────────────────────────────────────────

/**
 * The PSR-7 boundary of the runtime: builds server requests from the
 * superglobals or from Swoole's arrays, emits responses through the SAPI,
 * and holds the fixed 400 and 500 responses every driver shares.
 *
 * Preconditions: kariricode/http is installed and emit() runs before output.
 *
 * Thread-safety: one instance per worker.
 *
 * Side effects: fromGlobals() opens an output buffer that emit() discards,
 * so stray output cannot corrupt the status or the headers; emit() calls
 * header() and http_response_code() and writes the body in chunks.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Core\Http\HttpMessageFactory;
 *
 * $factory = new HttpMessageFactory();
 * $request = $factory->fromSwoole(
 *     server: ['request_method' => 'POST', 'request_uri' => '/orders'],
 *     headers: ['host' => 'shop.test', 'content-type' => 'application/json'],
 *     cookies: [],
 *     query: [],
 *     parsedBody: null,
 *     files: [],
 *     body: '{"quantity":2}',
 * );
 *
 * assert($request->getMethod() === 'POST' && (string) $request->getBody() === '{"quantity":2}');
 * assert($factory->serverErrorResponse()->getStatusCode() === 500);
 * ```
 *
 * References: SPEC-001 §9; CWE-209 (no details in error responses).
 * ARFA 1.3 P4: one HTTP boundary.
 *
 * @see https://github.com/KaririCode-PHP/http
 *
 * @api
 */
final class HttpMessageFactory
{
    private const int CHUNK_BYTES = 8192;

    private readonly HttpFactory $psr17;

    /**
     * Output-buffer level at the start of the current request. Buffers
     * above it were opened by the application and hold stray output;
     * buffers at or below it belong to the SAPI and are left alone.
     */
    private int $bufferBaseline;

    /**
     * @throws ConfigurationException RT_9403 when kariricode/http is not installed
     */
    public function __construct()
    {
        if (!self::isAvailable()) {
            throw MissingDependencyException::httpMessages();
        }

        $this->psr17 = new HttpFactory();
        $this->bufferBaseline = ob_get_level();
    }

    /** PSR-7/PSR-17 messages (enough for the RoadRunner driver). */
    public static function isAvailable(): bool
    {
        return class_exists(HttpFactory::class);
    }

    /** Server-request creation from superglobals or arrays. */
    public static function canCreateServerRequests(): bool
    {
        return self::isAvailable() && class_exists(ServerRequest::class);
    }

    // ── Requests ─────────────────────────────────────────────────────────

    /**
     * Starts a SAPI request: marks the output-buffer baseline and opens a
     * request buffer, then builds the request from superglobals.
     *
     * The buffer captures stray output (echo, var_dump) from handler
     * code. Without it, and with output_buffering=0 — the default when
     * no php.ini is installed, as in the official Docker images — the
     * first stray byte sends the headers and the PSR-7 status and headers
     * are lost. emit() and emitServerError() discard it before writing.
     */
    public function fromGlobals(): ServerRequestInterface
    {
        $this->bufferBaseline = ob_get_level();
        ob_start();

        return ServerRequest::fromGlobals();
    }

    /**
     * Builds the request from the arrays of a Swoole\Http\Request.
     *
     * Swoole exposes lowercase server keys and bare header names; they
     * are reshaped into $_SERVER conventions (REQUEST_METHOD, HTTP_HOST,
     * REMOTE_ADDR…) so getServerParams() means the same thing under
     * every driver and middleware such as trusted-proxy resolution works.
     * As in $_SERVER, header names that differ only in "-" and "_" become
     * one key and the last one counts, so a proxy in front must drop names
     * with an underscore.
     *
     * @param array<array-key, mixed> $server Swoole\Http\Request::$server
     * @param array<array-key, mixed> $headers Swoole\Http\Request::$header
     * @param array<array-key, mixed> $cookies
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed>|null $parsedBody
     * @param array<array-key, mixed> $files Swoole\Http\Request::$files
     */
    public function fromSwoole(
        array $server,
        array $headers,
        array $cookies,
        array $query,
        ?array $parsedBody,
        array $files,
        string $body,
    ): ServerRequestInterface {
        // Header-derived keys win over Swoole's own, as later writes to
        // $_SERVER would.
        $serverParams = array_combine(array_map(self::serverKey(...), array_keys($headers)), $headers)
            + array_change_key_case($server, CASE_UPPER);

        $request = ServerRequest::fromServer($serverParams, Stream::fromString($body));
        /** @var mixed $queryString Psalm reports a mixed assignment that no @var declares (E-077); a server parameter can hold anything. */
        $queryString = $serverParams['QUERY_STRING'] ?? null;

        if (is_string($queryString) && $queryString !== '' && $request->getUri()->getQuery() === '') {
            $request = $request->withUri($request->getUri()->withQuery($queryString), true);
        }

        return $request->withCookieParams($cookies)
            ->withQueryParams($query)
            ->withParsedBody($parsedBody)
            ->withUploadedFiles(UploadedFile::treeFromGlobals($files));
    }

    /** "content-type" → CONTENT_TYPE, "x-forwarded-for" → HTTP_X_FORWARDED_FOR. */
    private static function serverKey(int|string $header): string
    {
        $key = strtoupper(str_replace(search: '-', replace: '_', subject: (string) $header));

        return in_array(needle: $key, haystack: ['CONTENT_TYPE', 'CONTENT_LENGTH'], strict: true) ? $key : 'HTTP_' . $key;
    }

    // ── Responses ────────────────────────────────────────────────────────

    public function serverErrorResponse(?string $correlationId = null): ResponseInterface
    {
        $response = $this->jsonError(500, 'Internal Server Error');

        if ($correlationId === null || preg_match('/\A[A-Za-z0-9._-]{1,128}\z/', $correlationId) !== 1) {
            return $response;
        }

        return $response->withHeader('X-Correlation-ID', $correlationId);
    }

    public function badRequestResponse(): ResponseInterface
    {
        return $this->jsonError(400, 'Bad Request');
    }

    // ── SAPI emission ────────────────────────────────────────────────────

    /**
     * Writes a response through the SAPI. When its body fails before any
     * output left PHP, the headers it had set are removed again, so the
     * generic 500 does not carry them.
     *
     * @throws Throwable what the body stream throws while it is read
     */
    public function emit(ResponseInterface $response): void
    {
        $this->discardApplicationBuffers();

        if (!headers_sent()) {
            $status = $response->getStatusCode();

            foreach ($response->getHeaders() as $name => $values) {
                $replace = strcasecmp((string) $name, 'Set-Cookie') !== 0;

                foreach ($values as $value) {
                    header(header: "{$name}: {$value}", replace: $replace, response_code: $status);
                    $replace = false;
                }
            }

            http_response_code($status);
        }

        try {
            $this->emitBody($response->getBody());
        } catch (Throwable $exception) {
            self::removeHeadersOf($response);

            throw $exception;
        }
    }

    /**
     * Best-effort generic 500, without the output that PHP still holds.
     * When output already left PHP, the status line is on the wire and
     * appending a JSON body would corrupt the response, so nothing more
     * is sent.
     */
    public function emitServerError(?string $correlationId = null): void
    {
        $this->discardApplicationBuffers();

        if (headers_sent()) {
            return;
        }

        if (self::bufferAllows(PHP_OUTPUT_HANDLER_CLEANABLE)) {
            ob_clean();
        }

        $this->emit($this->serverErrorResponse($correlationId));
    }

    // ── Internals ────────────────────────────────────────────────────────

    private function jsonError(int $status, string $message): ResponseInterface
    {
        return $this->psr17->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->psr17->createStream('{"error":"' . $message . '"}'));
    }

    private function emitBody(StreamInterface $body): void
    {
        if ($body->isSeekable()) {
            $body->rewind();
        }

        if (!$body->isReadable()) {
            echo $body;

            return;
        }

        while (!$body->eof()) {
            $chunk = $body->read(self::CHUNK_BYTES);

            if ($chunk === '') {
                break;
            }

            echo $chunk;
        }
    }

    private static function removeHeadersOf(ResponseInterface $response): void
    {
        if (headers_sent()) {
            return;
        }

        foreach (array_keys($response->getHeaders()) as $name) {
            header_remove((string) $name);
        }
    }

    /**
     * Stops at a buffer that PHP does not let go, such as ob_gzhandler
     * after its first flush: what it holds stays part of the response.
     */
    private function discardApplicationBuffers(): void
    {
        while (ob_get_level() > $this->bufferBaseline && self::bufferAllows(PHP_OUTPUT_HANDLER_REMOVABLE)) {
            ob_end_clean();
        }
    }

    /** Whether PHP lets the innermost output buffer be cleaned or removed; false without a buffer. */
    private static function bufferAllows(int $flag): bool
    {
        $status = ob_get_status();

        return isset($status['flags']) && is_int($status['flags']) && ($status['flags'] & $flag) !== 0;
    }
}
