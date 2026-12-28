<?php

declare(strict_types=1);

namespace KaririCode\Runtime\ValueObject;

use KaririCode\Runtime\Exception\ConfigurationException;
use KaririCode\Runtime\Exception\InvalidListenAddressException;

// ── ListenAddress ────────────────────────────────────────────────────
// A validated bind address for servers the runtime starts itself
// (Swoole). Accepted forms:
//
//   0.0.0.0:8000   host:port
//   localhost      host only (port 8000)
//   [::1]:8000     bracketed IPv6 with port
//   ::1            bare IPv6 (port 8000)
//
// The host is stored without brackets because socket APIs expect the
// bare address; isIpv6 tells the server to open an IPv6 socket.
// ─────────────────────────────────────────────────────────────────────

/**
 * A validated bind address for the servers the runtime starts itself:
 * host:port, a host alone (port 8000), a bracketed IPv6 address with a
 * port, or a bare IPv6 address.
 *
 * Preconditions: the host is not empty and the port is an integer from 1
 * to 65535; anything else fails with RT_9411.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\ValueObject\ListenAddress;
 *
 * $address = ListenAddress::fromString('[::1]:8080');
 *
 * assert($address->host === '::1' && $address->port === 8080 && $address->isIpv6);
 * assert(ListenAddress::fromString('0.0.0.0')->port === 8000);
 * ```
 *
 * References: SPEC-001 §10; RFC 3986 §3.2.2 (bracketed IPv6 literals).
 * ARFA 1.3 P1: immutable value.
 *
 * @see https://www.rfc-editor.org/rfc/rfc3986#section-3.2.2
 *
 * @api
 */
final readonly class ListenAddress
{
    private const int DEFAULT_PORT = 8000;

    private function __construct(
        public string $host,
        public int $port,
        public bool $isIpv6,
    ) {}

    /**
     * @throws ConfigurationException RT_9411 when the host is missing or the port is not in 1–65535
     */
    public static function fromString(string $listen): self
    {
        $listen = trim($listen);

        if (str_starts_with($listen, '[')) {
            $closingBracket = strpos($listen, ']');

            if ($closingBracket === false) {
                throw InvalidListenAddressException::unterminatedIpv6($listen);
            }

            $rest = substr($listen, $closingBracket + 1);

            if ($rest !== '' && !str_starts_with($rest, ':')) {
                throw InvalidListenAddressException::textAfterIpv6($listen);
            }

            return self::build(listen: $listen, host: substr(string: $listen, offset: 1, length: $closingBracket - 1), port: substr($rest, 1), isIpv6: true);
        }

        if (substr_count($listen, ':') > 1) {
            return self::build(listen: $listen, host: $listen, port: '', isIpv6: true);
        }

        $lastColon = strrpos($listen, ':');

        if ($lastColon === false) {
            return self::build(listen: $listen, host: $listen, port: '', isIpv6: false);
        }

        return self::build(listen: $listen, host: substr(string: $listen, offset: 0, length: $lastColon), port: substr($listen, $lastColon + 1), isIpv6: false);
    }

    private static function build(string $listen, string $host, string $port, bool $isIpv6): self
    {
        if ($host === '') {
            throw InvalidListenAddressException::missingHost($listen);
        }

        if ($port === '') {
            return new self(host: $host, port: self::DEFAULT_PORT, isIpv6: $isIpv6);
        }

        $number = filter_var(value: $port, filter: FILTER_VALIDATE_INT, options: ['options' => ['min_range' => 1, 'max_range' => 65535]]);

        if ($number === false) {
            throw InvalidListenAddressException::portOutOfRange($listen);
        }

        return new self(host: $host, port: $number, isIpv6: $isIpv6);
    }
}
