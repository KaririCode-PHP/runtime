<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\ValueObject;

use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\ValueObject\RuntimeResult;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RuntimeResultTest extends TestCase
{
    #[Test]
    public function failureRateUsesAllRequestsAsDenominator(): void
    {
        $result = new RuntimeResult(DriverType::FrankenPhp, 90, 10, 1.0, 0, 1.0);

        self::assertSame(100, $result->totalRequests());
        self::assertEqualsWithDelta(0.10, $result->failureRate(), 1e-9);
    }

    #[Test]
    public function failureRateIsZeroBeforeAnyRequest(): void
    {
        self::assertSame(0.0, new RuntimeResult(DriverType::PhpFpm, 0, 0, 0.0, 0, 0.0)->failureRate());
    }

    #[Test]
    public function memoryPeakInMegabytes(): void
    {
        self::assertSame(2.5, new RuntimeResult(DriverType::Swoole, 0, 0, 0.0, 2_621_440, 0.0)->memoryPeakMb());
    }

    #[Test]
    public function memoryPeakIsRoundedToTwoDecimals(): void
    {
        // 10^12 bytes = 953674.3164… MiB: the divisor and the precision both show.
        self::assertSame(953674.32, new RuntimeResult(DriverType::Swoole, 0, 0, 0.0, 1_000_000_000_000, 0.0)->memoryPeakMb());
    }
}
