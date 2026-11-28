<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Configuration;

use KaririCode\Runtime\Configuration\Environment;
use KaririCode\Runtime\Exception\RuntimeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnvironmentTest extends TestCase
{
    public function testExplicitMapIgnoresProcessEnvironment(): void
    {
        $_SERVER['KC_ENV_TEST'] = 'from-process';

        try {
            $this->assertNull(new Environment([])->get('KC_ENV_TEST'));
            $this->assertSame('mapped', new Environment(['KC_ENV_TEST' => 'mapped'])->get('KC_ENV_TEST'));
        } finally {
            unset($_SERVER['KC_ENV_TEST']);
        }
    }

    public function testProcessEnvironmentFallsBackToServerSuperglobal(): void
    {
        $_SERVER['KC_ENV_TEST'] = 'server-value';

        try {
            $this->assertSame('server-value', new Environment()->get('KC_ENV_TEST'));
        } finally {
            unset($_SERVER['KC_ENV_TEST']);
        }
    }

    public function testIsEnabledUsesPhpTruthiness(): void
    {
        $env = new Environment(['ONE' => '1', 'WORD' => 'true', 'ZERO' => '0', 'EMPTY' => '']);

        $this->assertTrue($env->isEnabled('ONE'));
        $this->assertTrue($env->isEnabled('WORD'));
        $this->assertFalse($env->isEnabled('ZERO'));
        $this->assertFalse($env->isEnabled('EMPTY'));
        $this->assertFalse($env->isEnabled('MISSING'));
    }

    public function testIntegerParsesTrimmedValuesAndDefaultsWhenBlank(): void
    {
        $env = new Environment(['N' => ' 42 ', 'BLANK' => '  ']);

        $this->assertSame(42, $env->integer('N', 1));
        $this->assertSame(7, $env->integer('BLANK', 7));
        $this->assertSame(7, $env->integer('MISSING', 7));
    }

    public function testMalformedIntegerIsRejectedInsteadOfBecomingZero(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(9102);

        new Environment(['KARIRICODE_WORKERS' => '8 workers'])->integer('KARIRICODE_WORKERS', 4);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function booleanSpellings(): iterable
    {
        yield '1' => ['1', true];
        yield 'true' => ['true', true];
        yield 'on' => ['on', true];
        yield 'yes' => ['yes', true];
        yield '0' => ['0', false];
        yield 'false' => ['false', false];
        yield 'off' => ['off', false];
        yield 'no' => ['no', false];
    }

    #[DataProvider('booleanSpellings')]
    public function testBooleanAcceptsCommonSpellings(string $value, bool $expected): void
    {
        $this->assertSame($expected, new Environment(['FLAG' => $value])->boolean('FLAG', !$expected));
    }

    public function testMalformedBooleanIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(9102);

        new Environment(['KARIRICODE_HTTP2' => 'maybe'])->boolean('KARIRICODE_HTTP2', true);
    }
}
