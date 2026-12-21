<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Provider;

use KaririCode\Contract\Environment\EnvironmentResolver;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Provider\RuntimeServiceProvider;
use KaririCode\Runtime\Runtime;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Tests\Fixture\InMemoryContainer;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RuntimeServiceProviderTest extends TestCase
{
    #[Test]
    public function registersEveryBindingAsSingleton(): void
    {
        $container = new InMemoryContainer();

        new RuntimeServiceProvider()->register($container);

        self::assertSame(
            [WorkerConfig::class => true, RequestSandbox::class => true, Runtime::class => true],
            $container->singletons,
        );
    }

    #[Test]
    public function runtimeResolvedFromTheContainerSharesItsSandbox(): void
    {
        $container = new InMemoryContainer();
        new RuntimeServiceProvider()->register($container);
        $container->set(WorkerConfig::class, new WorkerConfig(DriverType::PhpFpm));

        $runtime = $container->get(Runtime::class);
        $sandbox = $container->get(RequestSandbox::class);

        self::assertInstanceOf(Runtime::class, $runtime);
        self::assertSame($sandbox, $runtime->sandbox);
    }

    #[Test]
    public function workerConfigReadsTheResolverOfTheApplication(): void
    {
        $resolver = self::createStub(EnvironmentResolver::class);
        $resolver->method('get')->willReturnMap([
            ['KARIRICODE_RUNTIME_DRIVER', 'phpfpm'],
            ['KARIRICODE_MAX_REQUESTS', '77'],
        ]);
        $container = new InMemoryContainer();
        new RuntimeServiceProvider($resolver)->register($container);

        $config = $container->get(WorkerConfig::class);

        self::assertInstanceOf(WorkerConfig::class, $config);
        self::assertSame([DriverType::PhpFpm, 77], [$config->driver, $config->maxRequests]);
    }

    #[Test]
    public function bindingsAreTheThreeRuntimeServices(): void
    {
        self::assertSame(
            [WorkerConfig::class, RequestSandbox::class, Runtime::class],
            array_keys(new RuntimeServiceProvider()->bindings()),
        );
    }

    #[Test]
    public function bootAddsNothing(): void
    {
        $container = new InMemoryContainer();
        $provider = new RuntimeServiceProvider();
        $provider->register($container);
        $bindings = $container->singletons;

        $provider->boot();

        self::assertSame($bindings, $container->singletons);
    }
}
