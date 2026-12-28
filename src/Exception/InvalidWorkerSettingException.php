<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── Exception: InvalidWorkerSettingException ─────────────────────────
// A worker setting out of range (code 9410).
// ─────────────────────────────────────────────────────────────────────

/**
 * A WorkerConfig setting out of range. The setting is named, quoted; the
 * value is typed data, outside the message (E-047).
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-010): a kariricode/contract Configuration failure, code RT_9410
 * (RtCode::InvalidWorkerSetting). Its private constructor fixes the code;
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
 * use KaririCode\Runtime\Enum\DriverType;
 * use KaririCode\Runtime\Exception\InvalidWorkerSettingException;
 * use KaririCode\Runtime\ValueObject\WorkerConfig;
 *
 * try {
 *     new WorkerConfig(DriverType::PhpFpm, workers: 0);
 * } catch (InvalidWorkerSettingException $refused) {
 *     assert($refused->setting === 'workers' && $refused->value === 0);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: ADR-003; KaririCode Specification 4.8.1 §8.4; ADR-008,
 * ADR-010.
 *
 * @see https://github.com/KaririCode-PHP/exception
 *
 * @api
 */
final class InvalidWorkerSettingException extends ConfigurationBase implements ConfigurationException
{
    /** The WorkerConfig setting. */
    public private(set) string $setting = '';

    /** The value given. */
    public private(set) int $value = 0;

    private function __construct(string $message)
    {
        parent::__construct(errorCode: RtCode::InvalidWorkerSetting, message: $message);
    }

    public static function belowOne(string $setting, int $value): self
    {
        $failure = new self('WorkerConfig setting ' . self::quote($setting) . ' is out of range: expected at least 1.');
        $failure->setting = $setting;
        $failure->value = $value;

        return $failure;
    }

    public static function negative(string $setting, int $value): self
    {
        $failure = new self('WorkerConfig setting ' . self::quote($setting) . ' is out of range: expected 0 or more.');
        $failure->setting = $setting;
        $failure->value = $value;

        return $failure;
    }
}
