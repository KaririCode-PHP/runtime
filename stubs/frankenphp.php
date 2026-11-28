<?php

// Signature stub for static analysis only (phpstan.neon scanFiles).
// Provided at runtime by the FrankenPHP SAPI; never loaded by Composer.

/**
 * Blocks until FrankenPHP delivers a request, runs $callback with the
 * request superglobals in place, and returns false when the worker must
 * stop. The callback's return value is discarded.
 */
function frankenphp_handle_request(callable $callback): bool
{
}
