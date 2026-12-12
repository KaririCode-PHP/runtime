<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Http;

use KaririCode\Runtime\Exception\ConfigurationException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;

// ── HttpMessageFactory ───────────────────────────────────────────────
// PSR-7 boundary of the runtime, built on nyholm/psr7 (+ psr7-server):
//
//   fromGlobals()   superglobals → ServerRequest   (FrankenPHP, FPM)
//   fromSwoole()    Swoole arrays → ServerRequest  (Swoole)
//   emit()          Response → SAPI (header()/echo)
//   *Response()     generic 400/500 bodies shared by every driver
//
// Request conversion delegates to ServerRequestCreator::fromArrays(),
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
// the exception goes to PSR-3 (CWE-209, OWASP A05:2021).
// ─────────────────────────────────────────────────────────────────────

/**
 * The PSR-7 boundary of the runtime: builds server requests from the
 * superglobals or from Swoole's arrays, emits responses through the SAPI,
 * and holds the fixed 400 and 500 responses every driver shares.
 *
 * Preconditions: nyholm/psr7 for responses (RT_9403 otherwise) and
 * nyholm/psr7-server for requests; emit() runs before any other output of
 * the request.
 *
 * Thread-safety: one instance per worker; the request creator is built on
 * first use and reused.
 *
 * Side effects: fromGlobals() opens an output buffer that emit() discards,
 * so stray output cannot corrupt the status or the headers; emit() calls
 * header() and http_response_code() and writes the body in chunks.
 *
 * Example:
 *
 *     $factory = new HttpMessageFactory();
 *     $factory->emit($kernel->handle($factory->fromGlobals()));
 *
 * References: SPEC-001 §9; CWE-209 (no details in error responses).
 * ARFA 1.3 P4: one HTTP boundary.
 *
 * @see https://github.com/Nyholm/psr7-server
 *
 * @api
 */
final class HttpMessageFactory
{
    private const int CHUNK_BYTES = 8192;

    private readonly Psr17Factory $psr17;

    private ?ServerRequestCreator $requestCreator = null;

    /**
     * Output-buffer level at the start of the current request. Buffers
     * above it were opened by the application and hold stray output;
     * buffers at or below it belong to the SAPI and are left alone.
     */
    private int $bufferBaseline;

    /**
     * @throws ConfigurationException RT_9403 when nyholm/psr7 is not installed
     */
    public function __construct()
    {
        if (!self::isAvailable()) {
            throw ConfigurationException::missingDependency('nyholm/psr7', 'PSR-7 messages');
        }

        $this->psr17 = new Psr17Factory();
        $this->bufferBaseline = ob_get_level();
    }

    /** PSR-7/PSR-17 messages (enough for the RoadRunner driver). */
    public static function isAvailable(): bool
    {
        return class_exists(Psr17Factory::class);
    }

    /** Server-request creation from superglobals or arrays. */
    public static function canCreateServerRequests(): bool
    {
        return self::isAvailable() && class_exists(ServerRequestCreator::class);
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

        return $this->requestCreator()->fromGlobals();
    }

    /**
     * Builds the request from the arrays of a Swoole\Http\Request.
     *
     * Swoole exposes lowercase server keys and bare header names; they
     * are reshaped into $_SERVER conventions (REQUEST_METHOD, HTTP_HOST,
     * REMOTE_ADDR…) so getServerParams() means the same thing under
     * every driver and middleware such as trusted-proxy resolution works.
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

        return $this->requestCreator()->fromArrays(
            $serverParams,
            $headers,
            $cookies,
            $query,
            $parsedBody,
            $files,
            $body,
        );
    }

    /** "content-type" → CONTENT_TYPE, "x-forwarded-for" → HTTP_X_FORWARDED_FOR. */
    private static function serverKey(int|string $header): string
    {
        $key = strtoupper(str_replace(search: '-', replace: '_', subject: (string) $header));

        return in_array(needle: $key, haystack: ['CONTENT_TYPE', 'CONTENT_LENGTH'], strict: true) ? $key : 'HTTP_' . $key;
    }

    // ── Responses ────────────────────────────────────────────────────────

    public function serverErrorResponse(): ResponseInterface
    {
        return $this->jsonError(500, 'Internal Server Error');
    }

    public function badRequestResponse(): ResponseInterface
    {
        return $this->jsonError(400, 'Bad Request');
    }

    // ── SAPI emission ────────────────────────────────────────────────────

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

        $this->emitBody($response->getBody());
    }

    /**
     * Best-effort generic 500. When the application already flushed
     * output, the status line is on the wire and appending a JSON body
     * would corrupt the response, so nothing more is sent.
     */
    public function emitServerError(): void
    {
        $this->discardApplicationBuffers();

        if (headers_sent()) {
            return;
        }

        $this->emit($this->serverErrorResponse());
    }

    // ── Internals ────────────────────────────────────────────────────────

    private function requestCreator(): ServerRequestCreator
    {
        if (!class_exists(ServerRequestCreator::class)) {
            throw ConfigurationException::missingDependency('nyholm/psr7-server', 'building server requests');
        }

        return $this->requestCreator ??= new ServerRequestCreator(
            $this->psr17,
            $this->psr17,
            $this->psr17,
            $this->psr17,
        );
    }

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

    private function discardApplicationBuffers(): void
    {
        while (ob_get_level() > $this->bufferBaseline) {
            ob_end_clean();
        }
    }
}
