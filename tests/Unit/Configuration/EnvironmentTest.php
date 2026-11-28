<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Configuration;

use KaririCode\Runtime\Configuration\Environment;
use KaririCode\Runtime\Exception\ConfigurationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnvironmentTest extends TestCase
{
    public function testExplicitMapIgnoresProcessEnvironment(): void
    {
        $_SERVER['KC_ENV_TEST'] = 'from-process';

        try {
            self::assertNull(new Environment([])->get('KC_ENV_TEST'));
            self::assertSame('mapped', new Environment(['KC_ENV_TEST' => 'mapped'])->get('KC_ENV_TEST'));
        } finally {
            unset($_SERVER['KC_ENV_TEST']);
        }
    }

    public function testProcessEnvironmentFallsBackToServerSuperglobal(): void
    {
        $_SERVER['KC_ENV_TEST'] = 'server-value';

        try {
            self::assertSame('server-value', new Environment()->get('KC_ENV_TEST'));
        } finally {
            unset($_SERVER['KC_ENV_TEST']);
        }
    }

    public function testIsEnabledUsesPhpTruthiness(): void
    {
        $env = new Environment(['ONE' => '1', 'WORD' => 'true', 'ZERO' => '0', 'EMPTY' => '']);

        self::assertTrue($env->isEnabled('ONE'));
        self::assertTrue($env->isEnabled('WORD'));
        self::assertFalse($env->isEnabled('ZERO'));
        self::assertFalse($env->isEnabled('EMPTY'));
        self::assertFalse($env->isEnabled('MISSING'));
    }

    public function testIntegerParsesTrimmedValuesAndDefaultsWhenBlank(): void
    {
        $env = new Environment(['N' => ' 42 ', 'BLANK' => '  ']);

        self::assertSame(42, $env->integer('N', 1));
        self::assertSame(7, $env->integer('BLANK', 7));
        self::assertSame(7, $env->integer('MISSING', 7));
    }

    public function testMalformedIntegerIsRejectedInsteadOfBecomingZero(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(9402);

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
        self::assertSame($expected, new Environment(['FLAG' => $value])->boolean('FLAG', !$expected));
    }

    public function testMalformedBooleanIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(9402);

        new Environment(['KARIRICODE_HTTP2' => 'maybe'])->boolean('KARIRICODE_HTTP2', true);
    }

    public function testProcessEnvironmentPrefersEnvOverServer(): void
    {
        $_ENV['KARIRICODE_TEST_ORDER'] = 'env';
        $_SERVER['KARIRICODE_TEST_ORDER'] = 'server';

        try {
            self::assertSame('env', (new Environment())->get('KARIRICODE_TEST_ORDER'));
        } finally {
            unset($_ENV['KARIRICODE_TEST_ORDER'], $_SERVER['KARIRICODE_TEST_ORDER']);
        }
    }

    public function testBooleanDefaultsWhenUnsetOrBlank(): void
    {
        $environment = new Environment(['KARIRICODE_HTTP2' => '   ']);

        self::assertTrue($environment->boolean('KARIRICODE_MISSING', true));
        self::assertFalse($environment->boolean('KARIRICODE_MISSING', false));
        self::assertTrue($environment->boolean('KARIRICODE_HTTP2', true), 'blank is unset, not "false"');
    }

    public function testValuesAreTrimmedIncludingNulBytes(): void
    {
        // trim() also strips NUL, which filter_var() alone keeps.
        $environment = new Environment(['KARIRICODE_MAX_REQUESTS' => " 42\0", 'KARIRICODE_HTTP2' => " yes\0"]);

        self::assertSame(42, $environment->integer('KARIRICODE_MAX_REQUESTS', 0));
        self::assertTrue($environment->boolean('KARIRICODE_HTTP2', false));
    }
}
