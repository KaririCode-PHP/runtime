<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

use RuntimeException as BaseRuntimeException;
use Throwable;

// ── RuntimeException ─────────────────────────────────────────────────
// Error code block: RT-9100–9199 (see composer.json extra.arfa).
//
//   RT-9100  unknownDriver            KARIRICODE_RUNTIME_DRIVER names no driver
//   RT-9101  driverUnavailable        driver requirements not met
//   RT-9102  invalidEnvironmentValue  malformed runtime environment variable
//   RT-9103  missingDependency        optional package required at runtime
//   RT-9130  sandboxRestoreFailed     service state could not be restored
//
// Every factory has a live throw site; unreachable codes are not kept.
// Messages never reach HTTP clients — drivers answer failures with a
// generic 500 and log the exception through PSR-3.
// ─────────────────────────────────────────────────────────────────────

final class RuntimeException extends BaseRuntimeException
{
    public static function unknownDriver(string $value): self
    {
        return new self(
            "RT-9100: Unknown runtime driver '{$value}'. Expected one of: frankenphp, roadrunner, swoole, phpfpm.",
            9100,
        );
    }

    public static function driverUnavailable(string $driver, string $requirement): self
    {
        return new self(
            "RT-9101: Runtime driver '{$driver}' is not available — requires {$requirement}.",
            9101,
        );
    }

    public static function invalidEnvironmentValue(string $name, string $value, string $expected): self
    {
        return new self(
            "RT-9102: Environment variable {$name}='{$value}' is invalid — expected {$expected}.",
            9102,
        );
    }

    public static function missingDependency(string $package, string $purpose): self
    {
        return new self(
            "RT-9103: {$package} is required for {$purpose}. Run: composer require {$package}",
            9103,
        );
    }

    /**
     * @param list<string> $serviceIds every service whose restore() failed
     */
    public static function sandboxRestoreFailed(array $serviceIds, Throwable $firstFailure): self
    {
        $services = implode("', '", $serviceIds);

        return new self(
            "RT-9130: RequestSandbox could not restore '{$services}': {$firstFailure->getMessage()}",
            9130,
            $firstFailure,
        );
    }
}
