<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Enum;

use KaririCode\Runtime\Configuration\Environment;
use KaririCode\Runtime\Exception\ConfigurationException;
use KaririCode\Runtime\Exception\DriverUnavailableException;
use KaririCode\Runtime\Exception\UnknownDriverException;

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

/**
 * Names the worker runtime and detects it from the markers the process
 * managers set.
 *
 * Preconditions: an explicit KARIRICODE_RUNTIME_DRIVER wins over detection;
 * an unknown name fails with RT_9400, and a RoadRunner worker started for
 * another plugin with RT_9401.
 *
 * Thread-safety: an enum; immutable.
 *
 * Side effects: none; detection only reads the environment.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Configuration\Environment;
 * use KaririCode\Runtime\Enum\DriverType;
 *
 * $driver = DriverType::fromEnvironment(new Environment(['KARIRICODE_RUNTIME_DRIVER' => 'swoole']));
 *
 * assert($driver === DriverType::Swoole && $driver->isPersistent());
 * assert(!DriverType::PhpFpm->isPersistent());
 * ```
 *
 * References: ADR-001; SPEC-001 §4, §6; ARFA 1.3 E-003 (backed enum).
 *
 * @see https://frankenphp.dev/docs/worker/
 *
 * @api
 */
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
     * @throws ConfigurationException RT_9400 when the value names no driver
     * @throws ConfigurationException RT_9401 when RR_MODE names a non-HTTP worker
     */
    public static function fromEnvironment(Environment $environment = new Environment()): self
    {
        $value = $environment->get('KARIRICODE_RUNTIME_DRIVER');

        if ($value === null || trim($value) === '') {
            return self::autoDetect($environment);
        }

        return self::tryFrom(strtolower(trim($value)))
            ?? throw UnknownDriverException::fromEnvironment($value);
    }

    /**
     * @throws ConfigurationException RT_9401 when RR_MODE names a non-HTTP worker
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
                : throw DriverUnavailableException::roadRunnerNotHttp();
        }

        return self::PhpFpm;
    }

    /** Whether the driver keeps the process alive across requests. */
    public function isPersistent(): bool
    {
        return $this !== self::PhpFpm;
    }
}
