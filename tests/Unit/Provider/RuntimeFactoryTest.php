<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Provider;

use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Provider\RuntimeFactory;
use KaririCode\Runtime\Sandbox\RequestSandbox;
use KaririCode\Runtime\Tests\Fixture\InMemoryContainer;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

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

        $this->assertSame($sandbox, $runtime->sandbox);
        $this->assertSame(DriverType::PhpFpm, $runtime->metrics()->driver);
    }

    public function testFallsBackWhenOptionalEntriesAreAbsent(): void
    {
        $container = new InMemoryContainer();
        $container->set(WorkerConfig::class, new WorkerConfig(DriverType::PhpFpm));

        $runtime = (new RuntimeFactory())($container);

        $this->assertSame([], $runtime->sandbox->serviceIds);
    }

    public function testRejectsEntriesOfTheWrongType(): void
    {
        $container = new InMemoryContainer();
        $container->set(WorkerConfig::class, 'not a config');

        $this->expectException(UnexpectedValueException::class);

        (new RuntimeFactory())($container);
    }
}
