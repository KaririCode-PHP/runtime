<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── Exception: InvalidEnvironmentValueException ──────────────────────
// An environment variable of the wrong form (code 9402).
// ─────────────────────────────────────────────────────────────────────

/**
 * An environment variable the runtime reads holds a value of the wrong
 * form. The variable is named, quoted; its value is typed data, outside
 * the message (E-047).
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-010): a kariricode/contract Configuration failure, code RT_9402
 * (RtCode::InvalidEnvironmentValue). Its private constructor fixes the
 * code; each named constructor states one rule. It implements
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
 * use KaririCode\Runtime\Exception\InvalidEnvironmentValueException;
 *
 * $environment = new Environment(['KARIRICODE_WORKERS' => 'four']);
 *
 * try {
 *     $environment->integer('KARIRICODE_WORKERS', 4);
 * } catch (InvalidEnvironmentValueException $refused) {
 *     assert($refused->name === 'KARIRICODE_WORKERS' && $refused->value === 'four');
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
final class InvalidEnvironmentValueException extends ConfigurationBase implements ConfigurationException
{
    /** The environment variable. */
    public private(set) string $name = '';

    /** Its value. */
    public private(set) string $value = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: RtCode::InvalidEnvironmentValue, message: $message);
    }

    public static function notAnInteger(string $name, string $value): self
    {
        $failure = new self('Environment variable ' . self::quote($name) . ' is malformed: expected an integer.');
        $failure->name = $name;
        $failure->value = $value;

        return $failure;
    }

    public static function notABoolean(string $name, string $value): self
    {
        $failure = new self('Environment variable ' . self::quote($name) . ' is malformed: expected a boolean (true/false, 1/0, on/off, yes/no).');
        $failure->name = $name;
        $failure->value = $value;

        return $failure;
    }
}
