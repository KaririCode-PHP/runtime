<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Core\Http;

use KaririCode\Runtime\Tests\Fixture\SapiHeaders;

// ── SAPI seams for HttpMessageFactory ────────────────────────────────
// Unqualified calls inside KaririCode\Runtime\Core\Http resolve to these
// functions before the global ones, so a test can see the headers the
// CLI SAPI would otherwise drop (laminas-httphandlerrunner tests its
// SapiEmitter the same way). Loaded by tests/bootstrap.php.
// ─────────────────────────────────────────────────────────────────────

function headers_sent(): bool
{
    return SapiHeaders::$recording ? SapiHeaders::$sent : \headers_sent();
}

function header(string $header, bool $replace = true, int $response_code = 0): void
{
    if (!SapiHeaders::$recording) {
        \header($header, $replace, $response_code);

        return;
    }

    SapiHeaders::$headers[] = [$header, $replace, $response_code];
}

function header_remove(string $name): void
{
    if (!SapiHeaders::$recording) {
        \header_remove($name);

        return;
    }

    SapiHeaders::$removals[] = $name;
    SapiHeaders::$headers = array_values(array_filter(SapiHeaders::$headers, static fn(array $header): bool => stripos($header[0], $name . ':') !== 0));
}

function http_response_code(int $response_code = 0): int|bool
{
    if (!SapiHeaders::$recording) {
        return \http_response_code($response_code);
    }

    if ($response_code > 0) {
        SapiHeaders::$status = $response_code;
    }

    return SapiHeaders::$status;
}
