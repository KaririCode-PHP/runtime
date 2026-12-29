<?php

declare(strict_types=1);

use KaririCode\Runtime\Tests\Fixture\FrankenPhpSimulator;

// Test polyfill for the FrankenPHP SAPI function. Like the real SAPI
// (and Symfony Runtime's own test stub), the callback's return value is
// discarded; false is returned when the simulated server stops. Each
// request writes into an output buffer of its own, which is sent after it,
// as FrankenPHP does with output_buffering on.

if (!function_exists('frankenphp_handle_request')) {
    function frankenphp_handle_request(callable $callback): bool
    {
        if (FrankenPhpSimulator::$pendingRequests <= 0) {
            return false;
        }

        --FrankenPhpSimulator::$pendingRequests;
        ++FrankenPhpSimulator::$requestsDelivered;
        ob_start();

        try {
            $callback();
        } finally {
            ob_end_flush();
        }

        return true;
    }
}
