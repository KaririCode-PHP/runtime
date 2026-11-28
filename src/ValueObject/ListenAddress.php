<?php

declare(strict_types=1);

namespace KaririCode\Runtime\ValueObject;

use KaririCode\Runtime\Exception\ConfigurationException;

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
                throw ConfigurationException::invalidListenAddress('unterminated IPv6 literal', $listen);
            }

            $rest = substr($listen, $closingBracket + 1);

            if ($rest !== '' && !str_starts_with($rest, ':')) {
                throw ConfigurationException::invalidListenAddress('unexpected text after the IPv6 literal', $listen);
            }

            return self::build($listen, substr($listen, 1, $closingBracket - 1), substr($rest, 1), true);
        }

        if (substr_count($listen, ':') > 1) {
            return self::build($listen, $listen, '', true);
        }

        $lastColon = strrpos($listen, ':');

        if ($lastColon === false) {
            return self::build($listen, $listen, '', false);
        }

        return self::build($listen, substr($listen, 0, $lastColon), substr($listen, $lastColon + 1), false);
    }

    private static function build(string $listen, string $host, string $port, bool $isIpv6): self
    {
        if ($host === '') {
            throw ConfigurationException::invalidListenAddress('missing host', $listen);
        }

        if ($port === '') {
            return new self($host, self::DEFAULT_PORT, $isIpv6);
        }

        $number = filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);

        if ($number === false) {
            throw ConfigurationException::invalidListenAddress('the port must be an integer from 1 to 65535', $listen);
        }

        return new self($host, $number, $isIpv6);
    }
}
