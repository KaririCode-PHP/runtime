<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Provider;

use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Contract\ErrorHandling\ErrorHandler;
use KaririCode\Runtime\Exception\ContainerEntryException;
use KaririCode\Runtime\Provider\RuntimeFactory;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Tests\Fixture\InMemoryContainer;
use KaririCode\Runtime\Tests\Fixture\RecordingErrorHandler;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class RuntimeFactoryTest extends TestCase
{
    #[Test]
    public function usesTheContainersSandboxInstance(): void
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

    #[Test]
    public function fallsBackWhenOptionalEntriesAreAbsent(): void
    {
        $container = new InMemoryContainer();
        $container->set(WorkerConfig::class, new WorkerConfig(DriverType::PhpFpm));

        $runtime = (new RuntimeFactory())($container);

        self::assertSame([], $runtime->sandbox->serviceIds);
        self::assertNull($runtime->errorHandler);
    }

    #[Test]
    public function usesTheErrorHandlerBoundUnderTheContractsName(): void
    {
        $errors = new RecordingErrorHandler();
        $container = new InMemoryContainer();
        $container->set(WorkerConfig::class, new WorkerConfig(DriverType::PhpFpm));
        $container->set(ErrorHandler::class, $errors);

        $runtime = (new RuntimeFactory())($container);

        self::assertSame($errors, $runtime->errorHandler);
        self::assertSame(0, $errors->installations, 'run() installs it');
    }

    #[Group('fail-closed')]
    #[Test]
    public function rejectsAnErrorHandlerEntryOfTheWrongType(): void
    {
        $container = new InMemoryContainer();
        $container->set(WorkerConfig::class, new WorkerConfig(DriverType::PhpFpm));
        $container->set(ErrorHandler::class, new \stdClass());

        $this->expectException(ContainerEntryException::class);
        $this->expectExceptionCode(9420);

        (new RuntimeFactory())($container);
    }

    #[Group('fail-closed')]
    #[Test]
    public function rejectsEntriesOfTheWrongType(): void
    {
        $container = new InMemoryContainer();
        $container->set(WorkerConfig::class, 'not a config');

        $this->expectException(ContainerEntryException::class);
        $this->expectExceptionCode(9420);

        (new RuntimeFactory())($container);
    }

    #[Group('fail-closed')]
    #[Test]
    public function rejectsALoggerEntryOfTheWrongType(): void
    {
        $container = new InMemoryContainer();
        $container->set(LoggerInterface::class, new \stdClass());

        $this->expectException(ContainerEntryException::class);

        (new RuntimeFactory())($container);
    }
}
