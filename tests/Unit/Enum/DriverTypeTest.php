<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Enum;

use KaririCode\Runtime\Configuration\Environment;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Exception\ConfigurationException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DriverTypeTest extends TestCase
{
    #[Test]
    public function explicitDriverIsCaseInsensitiveAndTrimmed(): void
    {
        self::assertSame(
            DriverType::FrankenPhp,
            DriverType::fromEnvironment(new Environment(['KARIRICODE_RUNTIME_DRIVER' => ' FrankenPHP '])),
        );
    }

    #[Group('fail-closed')]
    #[Test]
    public function unknownDriverRaisesCodedError(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(9400);

        DriverType::fromEnvironment(new Environment(['KARIRICODE_RUNTIME_DRIVER' => 'fpm']));
    }

    #[Test]
    public function blankDriverFallsBackToDetection(): void
    {
        self::assertSame(
            DriverType::PhpFpm,
            DriverType::fromEnvironment(new Environment(['KARIRICODE_RUNTIME_DRIVER' => ''])),
        );
    }

    #[Test]
    public function frankenPhpRequiresTheWorkerMarkerNotJustTheFunction(): void
    {
        // The test bootstrap defines frankenphp_handle_request(), exactly as
        // FrankenPHP classic mode does. Without the marker it is not a worker.
        self::assertTrue(function_exists('frankenphp_handle_request'));

        self::assertSame(DriverType::PhpFpm, DriverType::autoDetect(new Environment([])));
        self::assertSame(
            DriverType::FrankenPhp,
            DriverType::autoDetect(new Environment(['FRANKENPHP_WORKER' => '1'])),
        );
    }

    #[Test]
    public function roadRunnerIsDetectedOnlyForHttpWorkers(): void
    {
        self::assertSame(DriverType::RoadRunner, DriverType::autoDetect(new Environment(['RR_MODE' => 'http'])));
    }

    #[Group('fail-closed')]
    #[Test]
    public function nonHttpRoadRunnerWorkerIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionCode(9401);

        DriverType::autoDetect(new Environment(['RR_MODE' => 'jobs']));
    }

    #[Test]
    public function swooleIsNeverAutoDetected(): void
    {
        foreach ([[], ['FRANKENPHP_WORKER' => '0']] as $variables) {
            self::assertNotSame(DriverType::Swoole, DriverType::autoDetect(new Environment($variables)));
        }
    }

    #[Test]
    public function onlyPhpFpmIsNotPersistent(): void
    {
        self::assertFalse(DriverType::PhpFpm->isPersistent());
        self::assertTrue(DriverType::FrankenPhp->isPersistent());
        self::assertTrue(DriverType::RoadRunner->isPersistent());
        self::assertTrue(DriverType::Swoole->isPersistent());
    }

    #[Test]
    public function whitespaceOnlyDriverFallsBackToDetection(): void
    {
        self::assertSame(
            DriverType::PhpFpm,
            DriverType::fromEnvironment(new Environment(['KARIRICODE_RUNTIME_DRIVER' => '   '])),
        );
    }
}
