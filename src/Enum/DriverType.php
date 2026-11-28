<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Enum;

use KaririCode\Runtime\Configuration\Environment;
use KaririCode\Runtime\Exception\RuntimeException;

// ── DriverType ───────────────────────────────────────────────────────
// Identifies the worker runtime.
//
// Backed enum — ARFA 1.3 E-003 justification: each value is the literal
// an operator writes in KARIRICODE_RUNTIME_DRIVER, i.e. an external
// configuration contract that must stay stable across releases.
//
// Detection only trusts markers that the process manager itself sets:
//   FrankenPHP  function frankenphp_handle_request() AND FRANKENPHP_WORKER
//               (the function also exists in classic mode, where calling
//               it throws — Symfony Runtime checks the same marker)
//   RoadRunner  RR_MODE === 'http' (RoadRunner also spawns jobs, grpc,
//               temporal… workers; those are not HTTP workers)
//   PhpFpm      everything else: one request per script execution
//
// Swoole is never auto-detected: the extension is frequently loaded in
// FPM images, and a Swoole server is started by user code, so there is
// no marker proving the process should become one. Select it explicitly.
// ─────────────────────────────────────────────────────────────────────

enum DriverType: string
{
    case FrankenPhp = 'frankenphp';
    case RoadRunner = 'roadrunner';
    case Swoole = 'swoole';
    case PhpFpm = 'phpfpm';

    /**
     * Resolves KARIRICODE_RUNTIME_DRIVER (case-insensitive), falling back
     * to detection when it is unset or blank.
     *
     * @throws RuntimeException RT-9100 when the value names no driver
     * @throws RuntimeException RT-9101 when RR_MODE names a non-HTTP worker
     */
    public static function fromEnvironment(Environment $environment = new Environment()): self
    {
        $value = $environment->get('KARIRICODE_RUNTIME_DRIVER');

        if ($value === null || trim($value) === '') {
            return self::autoDetect($environment);
        }

        return self::tryFrom(strtolower(trim($value)))
            ?? throw RuntimeException::unknownDriver($value);
    }

    /**
     * @throws RuntimeException RT-9101 when RR_MODE names a non-HTTP worker
     */
    public static function autoDetect(Environment $environment = new Environment()): self
    {
        if (function_exists('frankenphp_handle_request') && $environment->isEnabled('FRANKENPHP_WORKER')) {
            return self::FrankenPhp;
        }

        $roadRunnerMode = $environment->get('RR_MODE');

        if ($roadRunnerMode !== null) {
            return $roadRunnerMode === 'http'
                ? self::RoadRunner
                : throw RuntimeException::driverUnavailable(
                    self::RoadRunner->value,
                    "RR_MODE='{$roadRunnerMode}' is not an HTTP worker; this runtime serves the http plugin only",
                );
        }

        return self::PhpFpm;
    }

    /** Whether the driver keeps the process alive across requests. */
    public function isPersistent(): bool
    {
        return $this !== self::PhpFpm;
    }
}
