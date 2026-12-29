<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── Exception: DriverUnavailableException ────────────────────────────
// A driver this process cannot run (code 9401).
// ─────────────────────────────────────────────────────────────────────

/**
 * A runtime driver whose server, extension or packages this process lacks.
 * The operator who deploys the application fixes it.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-010): a kariricode/contract Configuration failure, code RT_9401
 * (RtCode::DriverUnavailable). Its private constructor fixes the code;
 * each named constructor states one rule. It implements
 * ConfigurationException, so a catch of that name takes it with the other
 * failures of its block.
 *
 * Preconditions: built only by its named constructors; a message states
 * the rule and never repeats a value a client supplied (E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Configuration\Environment;
 * use KaririCode\Runtime\Enum\DriverType;
 * use KaririCode\Runtime\Exception\DriverUnavailableException;
 * use KaririCode\Runtime\Exception\RtCode;
 *
 * try {
 *     DriverType::fromEnvironment(new Environment(['RR_MODE' => 'jobs']));
 * } catch (DriverUnavailableException $refused) {
 *     assert($refused->errorCode === RtCode::DriverUnavailable);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: ADR-001; KaririCode Specification 4.8.1 §8.4; ADR-008,
 * ADR-010.
 *
 * @see https://github.com/KaririCode-PHP/exception
 *
 * @api
 */
final class DriverUnavailableException extends ConfigurationBase implements ConfigurationException
{
    /** The runtime driver, as KARIRICODE_RUNTIME_DRIVER names it. */
    public private(set) string $driver = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: RtCode::DriverUnavailable, message: $message);
    }

    public static function frankenPhpWorker(): self
    {
        $failure = new self('Runtime driver "frankenphp" is not available: it requires FrankenPHP worker mode (FRANKENPHP_WORKER) plus kariricode/http.');
        $failure->driver = 'frankenphp';

        return $failure;
    }

    public static function frankenPhpSapi(): self
    {
        $failure = new self('Runtime driver "frankenphp" is not available: it requires the FrankenPHP SAPI (frankenphp_handle_request() is undefined).');
        $failure->driver = 'frankenphp';

        return $failure;
    }

    public static function roadRunnerHttp(): self
    {
        $failure = new self('Runtime driver "roadrunner" is not available: it requires RR_MODE=http (set by RoadRunner) plus spiral/roadrunner-http and kariricode/http.');
        $failure->driver = 'roadrunner';

        return $failure;
    }

    public static function roadRunnerNotHttp(): self
    {
        $failure = new self('Runtime driver "roadrunner" is not available: it requires an HTTP worker (RR_MODE=http); this runtime serves the http plugin only.');
        $failure->driver = 'roadrunner';

        return $failure;
    }

    public static function swoole(): self
    {
        $failure = new self('Runtime driver "swoole" is not available: it requires ext-swoole or ext-openswoole plus kariricode/http.');
        $failure->driver = 'swoole';

        return $failure;
    }

    public static function phpFpm(): self
    {
        $failure = new self('Runtime driver "phpfpm" is not available: it requires kariricode/http.');
        $failure->driver = 'phpfpm';

        return $failure;
    }
}
