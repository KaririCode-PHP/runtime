<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\ValueObject;

use KaririCode\Runtime\Configuration\Environment;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\RecycleReason;
use KaririCode\Runtime\Exception\ConfigurationException;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WorkerConfigTest extends TestCase
{
    private const int MB = 1_048_576;

    #[Test]
    public function theDefaultsAreFourWorkersOf500RequestsOnPort8000(): void
    {
        $config = new WorkerConfig(DriverType::Swoole);

        self::assertSame(4, $config->workers);
        self::assertSame(500, $config->maxRequests);
        self::assertSame('0.0.0.0:8000', $config->listen);
        self::assertTrue($config->http2);
        self::assertSame(0, $config->memoryLimitMb);
    }

    /**
     * @return iterable<string, array{array{workers?: int, maxRequests?: int, listen?: string, memoryLimitMb?: int}}>
     */
    public static function invalidArguments(): iterable
    {
        yield 'zero workers' => [['workers' => 0]];
        yield 'negative max requests' => [['maxRequests' => -1]];
        yield 'negative memory limit' => [['memoryLimitMb' => -1]];
        yield 'port out of range' => [['listen' => '0.0.0.0:70000']];
        yield 'empty listen' => [['listen' => '']];
    }

    /**
     * @param array{workers?: int, maxRequests?: int, listen?: string, memoryLimitMb?: int} $arguments
     */
    #[DataProvider('invalidArguments')]
    #[Group('fail-closed')]
    #[Test]
    public function invariantsAreEnforced(array $arguments): void
    {
        $this->expectException(ConfigurationException::class);

        new WorkerConfig(DriverType::Swoole, ...$arguments);
    }

    #[Test]
    public function fromEnvironmentParsesEveryVariable(): void
    {
        $config = WorkerConfig::fromEnvironment(new Environment([
            'KARIRICODE_RUNTIME_DRIVER' => 'swoole',
            'KARIRICODE_WORKERS' => '8',
            'KARIRICODE_MAX_REQUESTS' => '1000',
            'KARIRICODE_LISTEN' => '[::1]:9000',
            'KARIRICODE_HTTP2' => '0',
            'KARIRICODE_MEMORY_LIMIT_MB' => '256',
        ]));

        self::assertSame(DriverType::Swoole, $config->driver);
        self::assertSame(8, $config->workers);
        self::assertSame(1000, $config->maxRequests);
        self::assertSame('[::1]:9000', $config->listen);
        self::assertFalse($config->http2);
        self::assertSame(256, $config->memoryLimitMb);
    }

    #[Test]
    public function http2AcceptsNumericTrue(): void
    {
        // Regression: v4.0.4 compared against the literal 'true', so "1" disabled HTTP/2.
        $config = WorkerConfig::fromEnvironment(new Environment([
            'KARIRICODE_RUNTIME_DRIVER' => 'swoole',
            'KARIRICODE_HTTP2' => '1',
        ]));

        self::assertTrue($config->http2);
    }

    #[Group('fail-closed')]
    #[Test]
    public function malformedVariableFailsAtBoot(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(9402);

        WorkerConfig::fromEnvironment(new Environment(['KARIRICODE_MAX_REQUESTS' => 'lots']));
    }

    #[Test]
    public function defaultMemoryThresholdStaysBelowPhpMemoryLimit(): void
    {
        // Regression: a fixed 128 MB default equals PHP's default memory_limit,
        // so the recycle could never fire before PHP's own fatal error.
        self::assertSame(102, WorkerConfig::defaultMemoryLimitMb('128M'));
        self::assertSame(819, WorkerConfig::defaultMemoryLimitMb('1G'));
        self::assertSame(0, WorkerConfig::defaultMemoryLimitMb('-1'));
        self::assertSame(0, WorkerConfig::defaultMemoryLimitMb('-2G'), 'any limit below zero disables the threshold');
        self::assertSame(0, WorkerConfig::defaultMemoryLimitMb(''), 'memory_limit unreadable');
    }

    #[Test]
    public function recycleReasonIsNullWithinLimits(): void
    {
        $config = new WorkerConfig(DriverType::FrankenPhp, maxRequests: 10, memoryLimitMb: 64);

        self::assertNull($config->recycleReason(9, 10 * self::MB));
    }

    #[Test]
    public function recycleReasonAfterMaxRequests(): void
    {
        $config = new WorkerConfig(DriverType::FrankenPhp, maxRequests: 10);

        self::assertSame(RecycleReason::MaxRequests, $config->recycleReason(10, 0));
    }

    #[Test]
    public function memoryTakesPrecedenceOverRequestCount(): void
    {
        $config = new WorkerConfig(DriverType::FrankenPhp, maxRequests: 10, memoryLimitMb: 64);

        self::assertSame(RecycleReason::MemoryLimit, $config->recycleReason(10, 65 * self::MB));
    }

    #[Test]
    public function zeroDisablesBothLimits(): void
    {
        $config = new WorkerConfig(DriverType::FrankenPhp, maxRequests: 0, memoryLimitMb: 0);

        self::assertNull($config->recycleReason(PHP_INT_MAX, PHP_INT_MAX));
    }

    #[Test]
    public function oneWorkerIsEnough(): void
    {
        self::assertSame(1, new WorkerConfig(DriverType::Swoole, workers: 1)->workers);
    }

    #[Test]
    public function fromEnvironmentDefaultsWhenNothingIsSet(): void
    {
        $config = WorkerConfig::fromEnvironment(new Environment(['KARIRICODE_RUNTIME_DRIVER' => 'swoole']));

        self::assertSame(4, $config->workers);
        self::assertSame(500, $config->maxRequests);
        self::assertSame('0.0.0.0:8000', $config->listen);
        self::assertTrue($config->http2);
    }

    #[Test]
    public function memoryAtTheLimitDoesNotRecycleYet(): void
    {
        $config = new WorkerConfig(DriverType::FrankenPhp, maxRequests: 0, memoryLimitMb: 64);

        self::assertNull($config->recycleReason(1, 64 * self::MB));
        self::assertSame(RecycleReason::MemoryLimit, $config->recycleReason(1, 64 * self::MB + 1));
    }
}
