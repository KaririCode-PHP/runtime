<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── Exception: ConfigurationException ────────────────────────────────
// A deployment the runtime cannot boot in (9400–9419).
// ─────────────────────────────────────────────────────────────────────

/**
 * Rejects the deployment at boot: a driver name the runtime does not
 * know, a driver whose SAPI, extension or packages are missing, a
 * malformed environment variable, a package the HTTP layer needs, a
 * worker setting out of range or a malformed listen address. Nothing is
 * served until the deployment is fixed; there is no fallback driver
 * (ADR-001). It extends InvalidArgumentException, as the value-object
 * errors of 4.0.5 did.
 *
 * Preconditions: built only through its named constructors; driver names,
 * variable names, packages and requirements come from the package's own
 * code.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     try {
 *         $config = WorkerConfig::fromEnvironment();
 *     } catch (ConfigurationException $e) {
 *         $rejected = $e->subject; // the malformed value, kept out of the message
 *     }
 *
 * References: ADR-001, ADR-008; Spec V4.3.3 §8.4 (Configuration family),
 * errata E-047. ARFA 1.3 P5: coded failures.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/README.md
 *
 * @api
 */
final class ConfigurationException extends ConfigurationBase implements RuntimeException
{
    /** The rejected value, outside the message; null when the failure rejects none. */
    public readonly ?string $subject;

    private function __construct(RtCode $code, string $message, ?string $subject = null)
    {
        parent::__construct($code, $message);
        $this->subject = $subject;
    }

    public static function unknownDriver(string $value): self
    {
        return new self(
            code: RtCode::UnknownDriver,
            message: 'KARIRICODE_RUNTIME_DRIVER names no runtime driver; expected frankenphp, roadrunner, swoole or phpfpm',
            subject: $value,
        );
    }

    public static function driverUnavailable(string $driver, string $requirement): self
    {
        return new self(RtCode::DriverUnavailable, 'Runtime driver ' . self::quote($driver) . " is not available: it requires {$requirement}");
    }

    public static function invalidEnvironmentValue(string $name, string $value, string $expected): self
    {
        return new self(
            code: RtCode::InvalidEnvironmentValue,
            message: 'Environment variable ' . self::quote($name) . " is malformed: expected {$expected}",
            subject: $value,
        );
    }

    public static function missingDependency(string $package, string $purpose): self
    {
        return new self(RtCode::MissingDependency, self::quote($package) . " is required for {$purpose}; install it with composer require {$package}");
    }

    public static function invalidWorkerSetting(string $setting, string $expected, int $value): self
    {
        return new self(
            code: RtCode::InvalidWorkerSetting,
            message: 'WorkerConfig setting ' . self::quote($setting) . " is out of range: expected {$expected}",
            subject: (string) $value,
        );
    }

    public static function invalidListenAddress(string $reason, string $listen): self
    {
        return new self(code: RtCode::InvalidListenAddress, message: "Listen address is malformed: {$reason}", subject: $listen);
    }
}
