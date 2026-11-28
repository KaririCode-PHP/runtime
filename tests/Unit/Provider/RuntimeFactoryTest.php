<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Provider;

use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Exception\ContainerEntryException;
use KaririCode\Runtime\Provider\RuntimeFactory;
use KaririCode\Runtime\Sandbox\RequestSandbox;
use KaririCode\Runtime\Tests\Fixture\InMemoryContainer;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class RuntimeFactoryTest extends TestCase
{
    public function testUsesTheContainersSandboxInstance(): void
    {
        // Regression: v4.0.4 bound one RequestSandbox in the container while
        // Runtime::boot() created another, so services registered through the
        // container were never restored.
        $sandbox = new RequestSandbox();
        $container = new InMemoryContainer();
        $container->set(RequestSandbox::class, $sandbox);
        $container->set(WorkerConfig::class, new WorkerConfig(DriverType::PhpFpm));

        $runtime = (new RuntimeFactory())($container);

        self::assertSame($sandbox, $runtime->sandbox);
        self::assertSame(DriverType::PhpFpm, $runtime->metrics()->driver);
    }

    public function testFallsBackWhenOptionalEntriesAreAbsent(): void
    {
        $container = new InMemoryContainer();
        $container->set(WorkerConfig::class, new WorkerConfig(DriverType::PhpFpm));

        $runtime = (new RuntimeFactory())($container);

        self::assertSame([], $runtime->sandbox->serviceIds);
    }

    public function testRejectsEntriesOfTheWrongType(): void
    {
        $container = new InMemoryContainer();
        $container->set(WorkerConfig::class, 'not a config');

        $this->expectException(ContainerEntryException::class);
        $this->expectExceptionCode(9420);

        (new RuntimeFactory())($container);
    }

    public function testRejectsALoggerEntryOfTheWrongType(): void
    {
        $container = new InMemoryContainer();
        $container->set(LoggerInterface::class, new \stdClass());

        $this->expectException(ContainerEntryException::class);

        (new RuntimeFactory())($container);
    }
}
