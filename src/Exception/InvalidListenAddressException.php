<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

use KaririCode\Exception\ConfigurationException as ConfigurationBase;

// ── Exception: InvalidListenAddressException ─────────────────────────
// A listen address of the wrong form (code 9411).
// ─────────────────────────────────────────────────────────────────────

/**
 * A listen address that is not host:port, [IPv6]:port or a port alone. The
 * address is typed data, outside the message (E-047).
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-010): a kariricode/contract Configuration failure, code RT_9411
 * (RtCode::InvalidListenAddress). Its private constructor fixes the code;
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
 * use KaririCode\Runtime\Exception\InvalidListenAddressException;
 * use KaririCode\Runtime\ValueObject\ListenAddress;
 *
 * try {
 *     ListenAddress::fromString('[::1:8080');
 * } catch (InvalidListenAddressException $refused) {
 *     assert($refused->listen === '[::1:8080');
 * }
 * assert(isset($refused));
 * ```
 *
 * References: ADR-006; KaririCode Specification 4.8.1 §8.4; ADR-008,
 * ADR-010.
 *
 * @see https://github.com/KaririCode-PHP/exception
 *
 * @api
 */
final class InvalidListenAddressException extends ConfigurationBase implements ConfigurationException
{
    /** The listen address given. */
    public private(set) string $listen = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: RtCode::InvalidListenAddress, message: $message);
    }

    public static function unterminatedIpv6(string $listen): self
    {
        $failure = new self('Listen address is malformed: unterminated IPv6 literal.');
        $failure->listen = $listen;

        return $failure;
    }

    public static function textAfterIpv6(string $listen): self
    {
        $failure = new self('Listen address is malformed: unexpected text after the IPv6 literal.');
        $failure->listen = $listen;

        return $failure;
    }

    public static function missingHost(string $listen): self
    {
        $failure = new self('Listen address is malformed: missing host.');
        $failure->listen = $listen;

        return $failure;
    }

    public static function portOutOfRange(string $listen): self
    {
        $failure = new self('Listen address is malformed: the port must be an integer from 1 to 65535.');
        $failure->listen = $listen;

        return $failure;
    }
}
