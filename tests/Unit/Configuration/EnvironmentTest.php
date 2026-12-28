<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Configuration;

use KaririCode\Contract\Environment\EnvironmentResolver;
use KaririCode\Runtime\Configuration\Environment;
use KaririCode\Runtime\Exception\ConfigurationException;
use KaririCode\Runtime\Exception\InvalidEnvironmentValueException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EnvironmentTest extends TestCase
{
    #[Test]
    public function explicitMapIgnoresProcessEnvironment(): void
    {
        $_SERVER['KC_ENV_TEST'] = 'from-process';

        try {
            self::assertNull(new Environment([])->get('KC_ENV_TEST'));
            self::assertSame('mapped', new Environment(['KC_ENV_TEST' => 'mapped'])->get('KC_ENV_TEST'));
        } finally {
            unset($_SERVER['KC_ENV_TEST']);
        }
    }

    #[Test]
    public function processEnvironmentFallsBackToServerSuperglobal(): void
    {
        $_SERVER['KC_ENV_TEST'] = 'server-value';

        try {
            self::assertSame('server-value', new Environment()->get('KC_ENV_TEST'));
        } finally {
            unset($_SERVER['KC_ENV_TEST']);
        }
    }

    #[Test]
    public function isEnabledUsesPhpTruthiness(): void
    {
        $env = new Environment(['ONE' => '1', 'WORD' => 'true', 'ZERO' => '0', 'EMPTY' => '']);

        self::assertTrue($env->isEnabled('ONE'));
        self::assertTrue($env->isEnabled('WORD'));
        self::assertFalse($env->isEnabled('ZERO'));
        self::assertFalse($env->isEnabled('EMPTY'));
        self::assertFalse($env->isEnabled('MISSING'));
    }

    #[Test]
    public function integerParsesTrimmedValuesAndDefaultsWhenBlank(): void
    {
        $env = new Environment(['N' => ' 42 ', 'BLANK' => '  ']);

        self::assertSame(42, $env->integer('N', 1));
        self::assertSame(7, $env->integer('BLANK', 7));
        self::assertSame(7, $env->integer('MISSING', 7));
    }

    #[Group('fail-closed')]
    #[Test]
    public function malformedIntegerIsRejectedInsteadOfBecomingZero(): void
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
    #[Test]
    public function booleanAcceptsCommonSpellings(string $value, bool $expected): void
    {
        self::assertSame($expected, new Environment(['FLAG' => $value])->boolean('FLAG', !$expected));
    }

    #[Group('fail-closed')]
    #[Test]
    public function malformedBooleanIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(9402);

        new Environment(['KARIRICODE_HTTP2' => 'maybe'])->boolean('KARIRICODE_HTTP2', true);
    }

    #[Test]
    public function processEnvironmentPrefersEnvOverServer(): void
    {
        $_ENV['KARIRICODE_TEST_ORDER'] = 'env';
        $_SERVER['KARIRICODE_TEST_ORDER'] = 'server';

        try {
            self::assertSame('env', (new Environment())->get('KARIRICODE_TEST_ORDER'));
        } finally {
            unset($_ENV['KARIRICODE_TEST_ORDER'], $_SERVER['KARIRICODE_TEST_ORDER']);
        }
    }

    #[Test]
    public function booleanDefaultsWhenUnsetOrBlank(): void
    {
        $environment = new Environment(['KARIRICODE_HTTP2' => '   ']);

        self::assertTrue($environment->boolean('KARIRICODE_MISSING', true));
        self::assertFalse($environment->boolean('KARIRICODE_MISSING', false));
        self::assertTrue($environment->boolean('KARIRICODE_HTTP2', true), 'blank is unset, not "false"');
    }

    #[Test]
    public function valuesAreTrimmedIncludingNulBytes(): void
    {
        // trim() also strips NUL, which filter_var() alone keeps.
        $environment = new Environment(['KARIRICODE_MAX_REQUESTS' => " 42\0", 'KARIRICODE_HTTP2' => " yes\0"]);

        self::assertSame(42, $environment->integer('KARIRICODE_MAX_REQUESTS', 0));
        self::assertTrue($environment->boolean('KARIRICODE_HTTP2', false));
    }

    #[Test]
    public function aResolverReplacesTheProcessEnvironment(): void
    {
        $_ENV['KARIRICODE_TEST_RESOLVER'] = 'process';
        $resolver = self::createStub(EnvironmentResolver::class);
        $resolver->method('get')->willReturnMap([['KARIRICODE_MAX_REQUESTS', '12'], ['KARIRICODE_WORKERS', 'many']]);

        try {
            $environment = new Environment($resolver);

            self::assertNull($environment->get('KARIRICODE_TEST_RESOLVER'));
            self::assertSame(12, $environment->integer('KARIRICODE_MAX_REQUESTS', 500));

            $this->expectException(InvalidEnvironmentValueException::class);
            $environment->integer('KARIRICODE_WORKERS', 4);
        } finally {
            unset($_ENV['KARIRICODE_TEST_RESOLVER']);
        }
    }
}
