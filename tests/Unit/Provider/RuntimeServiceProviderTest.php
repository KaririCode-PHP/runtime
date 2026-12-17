<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Provider;

use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Provider\RuntimeServiceProvider;
use KaririCode\Runtime\Runtime;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Tests\Fixture\InMemoryContainer;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use PHPUnit\Framework\TestCase;

final class RuntimeServiceProviderTest extends TestCase
{
    public function testRegistersEveryBindingAsSingleton(): void
    {
        $container = new InMemoryContainer();

        new RuntimeServiceProvider()->register($container);

        self::assertSame(
            [WorkerConfig::class => true, RequestSandbox::class => true, Runtime::class => true],
            $container->singletons,
        );
    }

    public function testRuntimeResolvedFromTheContainerSharesItsSandbox(): void
    {
        $container = new InMemoryContainer();
        new RuntimeServiceProvider()->register($container);
        $container->set(WorkerConfig::class, new WorkerConfig(DriverType::PhpFpm));

        $runtime = $container->get(Runtime::class);
        $sandbox = $container->get(RequestSandbox::class);

        self::assertInstanceOf(Runtime::class, $runtime);
        self::assertSame($sandbox, $runtime->sandbox);
    }

    public function testBindingsAreTheThreeRuntimeServices(): void
    {
        self::assertSame(
            [WorkerConfig::class, RequestSandbox::class, Runtime::class],
            array_keys(new RuntimeServiceProvider()->bindings()),
        );
    }

    public function testBootAddsNothing(): void
    {
        $container = new InMemoryContainer();
        $provider = new RuntimeServiceProvider();
        $provider->register($container);
        $bindings = $container->singletons;

        $provider->boot();

        self::assertSame($bindings, $container->singletons);
    }
}
