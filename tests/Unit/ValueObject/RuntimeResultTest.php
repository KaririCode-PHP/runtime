<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\ValueObject;

use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\ValueObject\RuntimeResult;
use PHPUnit\Framework\TestCase;

final class RuntimeResultTest extends TestCase
{
    public function testFailureRateUsesAllRequestsAsDenominator(): void
    {
        $result = new RuntimeResult(DriverType::FrankenPhp, 90, 10, 1.0, 0, 1.0);

        $this->assertSame(100, $result->totalRequests());
        $this->assertEqualsWithDelta(0.10, $result->failureRate(), 1e-9);
    }

    public function testFailureRateIsZeroBeforeAnyRequest(): void
    {
        $this->assertSame(0.0, new RuntimeResult(DriverType::PhpFpm, 0, 0, 0.0, 0, 0.0)->failureRate());
    }

    public function testMemoryPeakInMegabytes(): void
    {
        $this->assertSame(2.5, new RuntimeResult(DriverType::Swoole, 0, 0, 0.0, 2_621_440, 0.0)->memoryPeakMb());
    }
}
