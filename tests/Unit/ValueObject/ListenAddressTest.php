<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\ValueObject;

use KaririCode\Runtime\Exception\InvalidListenAddressException;
use KaririCode\Runtime\Exception\RtCode;
use KaririCode\Runtime\ValueObject\ListenAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ListenAddressTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, int, bool}>
     */
    public static function validAddresses(): iterable
    {
        yield 'ipv4 with port' => ['0.0.0.0:8080', '0.0.0.0', 8080, false];
        yield 'hostname only' => ['localhost', 'localhost', 8000, false];
        yield 'bracketed ipv6' => ['[::1]:9000', '::1', 9000, true];
        yield 'bracketed ipv6 without port' => ['[::]', '::', 8000, true];
        yield 'bare ipv6' => ['::1', '::1', 8000, true];
        yield 'surrounding whitespace' => [' 0.0.0.0:8080 ', '0.0.0.0', 8080, false];
        yield 'lowest port' => ['0.0.0.0:1', '0.0.0.0', 1, false];
        yield 'highest port' => ['0.0.0.0:65535', '0.0.0.0', 65535, false];
    }

    #[DataProvider('validAddresses')]
    #[Test]
    public function parsesSupportedForms(string $listen, string $host, int $port, bool $isIpv6): void
    {
        $address = ListenAddress::fromString($listen);

        self::assertSame($host, $address->host, 'IPv6 hosts must be stored without brackets');
        self::assertSame($port, $address->port);
        self::assertSame($isIpv6, $address->isIpv6);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidAddresses(): iterable
    {
        yield 'non numeric port' => ['0.0.0.0:http', 'the port must be an integer from 1 to 65535'];
        yield 'port zero' => ['0.0.0.0:0', 'the port must be an integer from 1 to 65535'];
        yield 'port above the range' => ['0.0.0.0:65536', 'the port must be an integer from 1 to 65535'];
        yield 'missing host' => [':8000', 'missing host'];
        yield 'unterminated ipv6' => ['[::1:8000', 'unterminated IPv6 literal'];
        yield 'garbage after ipv6' => ['[::1]8000', 'unexpected text after the IPv6 literal'];
    }

    #[DataProvider('invalidAddresses')]
    #[Group('fail-closed')]
    #[Test]
    public function rejectsInvalidFormsWithTheReason(string $listen, string $reason): void
    {
        try {
            ListenAddress::fromString($listen);
            self::fail('RT_9411 expected');
        } catch (InvalidListenAddressException $exception) {
            self::assertSame(RtCode::InvalidListenAddress, $exception->errorCode);
            self::assertSame("[RT_9411] Listen address is malformed: {$reason}.", $exception->getMessage());
            self::assertSame($listen, $exception->listen);
        }
    }
}
