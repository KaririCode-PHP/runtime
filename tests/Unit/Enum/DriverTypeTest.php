<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Enum;

use KaririCode\Runtime\Configuration\Environment;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Exception\RuntimeException;
use PHPUnit\Framework\TestCase;

final class DriverTypeTest extends TestCase
{
    public function testExplicitDriverIsCaseInsensitiveAndTrimmed(): void
    {
        $this->assertSame(
            DriverType::FrankenPhp,
            DriverType::fromEnvironment(new Environment(['KARIRICODE_RUNTIME_DRIVER' => ' FrankenPHP '])),
        );
    }

    public function testUnknownDriverRaisesCodedError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(9100);

        DriverType::fromEnvironment(new Environment(['KARIRICODE_RUNTIME_DRIVER' => 'fpm']));
    }

    public function testBlankDriverFallsBackToDetection(): void
    {
        $this->assertSame(
            DriverType::PhpFpm,
            DriverType::fromEnvironment(new Environment(['KARIRICODE_RUNTIME_DRIVER' => ''])),
        );
    }

    public function testFrankenPhpRequiresTheWorkerMarkerNotJustTheFunction(): void
    {
        // The test bootstrap defines frankenphp_handle_request(), exactly as
        // FrankenPHP classic mode does. Without the marker it is not a worker.
        $this->assertTrue(function_exists('frankenphp_handle_request'));

        $this->assertSame(DriverType::PhpFpm, DriverType::autoDetect(new Environment([])));
        $this->assertSame(
            DriverType::FrankenPhp,
            DriverType::autoDetect(new Environment(['FRANKENPHP_WORKER' => '1'])),
        );
    }

    public function testRoadRunnerIsDetectedOnlyForHttpWorkers(): void
    {
        $this->assertSame(DriverType::RoadRunner, DriverType::autoDetect(new Environment(['RR_MODE' => 'http'])));
    }

    public function testNonHttpRoadRunnerWorkerIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(9101);

        DriverType::autoDetect(new Environment(['RR_MODE' => 'jobs']));
    }

    public function testSwooleIsNeverAutoDetected(): void
    {
        foreach ([[], ['FRANKENPHP_WORKER' => '0']] as $variables) {
            $this->assertNotSame(DriverType::Swoole, DriverType::autoDetect(new Environment($variables)));
        }
    }

    public function testOnlyPhpFpmIsNotPersistent(): void
    {
        $this->assertFalse(DriverType::PhpFpm->isPersistent());
        $this->assertTrue(DriverType::FrankenPhp->isPersistent());
        $this->assertTrue(DriverType::RoadRunner->isPersistent());
        $this->assertTrue(DriverType::Swoole->isPersistent());
    }
}
