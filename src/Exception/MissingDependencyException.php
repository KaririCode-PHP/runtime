<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── Exception: MissingDependencyException ────────────────────────────
// A package the runtime needs, not installed (code 9403).
// ─────────────────────────────────────────────────────────────────────

/**
 * A package the runtime needs is not installed. The application installs
 * it.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-010): a kariricode/contract Configuration failure, code RT_9403
 * (RtCode::MissingDependency). Its private constructor fixes the code;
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
 * use KaririCode\Runtime\Exception\MissingDependencyException;
 * use KaririCode\Runtime\Exception\RtCode;
 *
 * // thrown by new HttpMessageFactory() when kariricode/http is not installed
 * $refused = MissingDependencyException::httpMessages();
 *
 * assert($refused->package === 'kariricode/http');
 * assert($refused->errorCode === RtCode::MissingDependency);
 * ```
 *
 * References: ADR-004; KaririCode Specification 4.8.1 §8.4; ADR-008,
 * ADR-010.
 *
 * @see https://github.com/KaririCode-PHP/exception
 *
 * @api
 */
final class MissingDependencyException extends ConfigurationBase implements ConfigurationException
{
    /** The Composer package to install. */
    public private(set) string $package = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: RtCode::MissingDependency, message: $message);
    }

    public static function httpMessages(): self
    {
        $failure = new self('"kariricode/http" is required for PSR-7 messages; install it with composer require kariricode/http.');
        $failure->package = 'kariricode/http';

        return $failure;
    }
}
