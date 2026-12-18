<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── Exception: UnknownDriverException ────────────────────────────────
// A driver name the runtime does not know (code 9400).
// ─────────────────────────────────────────────────────────────────────

/**
 * KARIRICODE_RUNTIME_DRIVER names no runtime driver. The value is typed
 * data, outside the message (E-047).
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-010): a kariricode/contract Configuration failure, code RT_9400
 * (RtCode::UnknownDriver). Its private constructor fixes the code; each
 * named constructor states one rule. It implements ConfigurationException,
 * so a catch of that name takes it with the other failures of its block.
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
 *     putenv('KARIRICODE_RUNTIME_DRIVER=apache'); DriverType::detect();   // UnknownDriverException RT_9400
 *
 * References: ADR-001; KaririCode Specification 4.8.1 §8.4; ADR-008,
 * ADR-010.
 *
 * @see https://github.com/KaririCode-PHP/exception
 *
 * @api
 */
final class UnknownDriverException extends ConfigurationBase implements ConfigurationException
{
    /** The value of KARIRICODE_RUNTIME_DRIVER. */
    public private(set) string $value = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: RtCode::UnknownDriver, message: $message);
    }

    public static function fromEnvironment(string $value): self
    {
        $failure = new self('KARIRICODE_RUNTIME_DRIVER names no runtime driver; expected frankenphp, roadrunner, swoole or phpfpm.');
        $failure->value = $value;

        return $failure;
    }
}
