<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Core\Sandbox;

use KaririCode\Runtime\Contract\Sandboxable;
use KaririCode\Runtime\Exception\SandboxException;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Core\Sandbox\SandboxSnapshot;
use KaririCode\Runtime\Tests\Fixture\StatefulService;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RequestSandboxTest extends TestCase
{
    #[Test]
    public function restoresStateMutatedDuringTheRequest(): void
    {
        $sandbox = new RequestSandbox();
        $service = new StatefulService(['tenant' => null]);
        $sandbox->register('tenant', $service);

        $snapshots = $sandbox->before();
        $service->state = ['tenant' => 'acme'];
        $sandbox->after($snapshots);

        self::assertSame(['tenant' => null], $service->state);
        self::assertSame(1, $sandbox->cyclesCompleted);
    }

    #[Test]
    public function restoresEveryServiceBeforeReportingFailures(): void
    {
        // Regression: v4.0.4 stopped at the first failing restore, leaving
        // later services dirty and skipping the RequestEnd event.
        $sandbox = new RequestSandbox();
        $broken = new StatefulService([], failOnRestore: true);
        $healthy = new StatefulService(['user' => null]);
        $sandbox->register('broken', $broken);
        $sandbox->register('healthy', $healthy);

        $snapshots = $sandbox->before();
        $healthy->state = ['user' => 'mallory'];

        try {
            $sandbox->after($snapshots);
            self::fail('RT_9430 expected');
        } catch (SandboxException $exception) {
            self::assertSame(9430, $exception->getCode());
            self::assertSame(['broken'], $exception->serviceIds);
            self::assertStringContainsString('"broken"', $exception->getMessage());
            self::assertNotNull($exception->getPrevious());
        }

        self::assertSame(['user' => null], $healthy->state);
        self::assertSame(1, $sandbox->cyclesCompleted);
    }

    #[Test]
    public function serviceUnregisteredDuringRequestIsSkipped(): void
    {
        $sandbox = new RequestSandbox();
        $service = new StatefulService(['x' => 1]);
        $sandbox->register('svc', $service);

        $snapshots = $sandbox->before();
        $sandbox->unregister('svc');
        $sandbox->after($snapshots);

        self::assertSame(0, $service->restores);
    }

    #[Test]
    public function serviceIdsIsAComputedView(): void
    {
        $sandbox = new RequestSandbox();
        $sandbox->register('a', new StatefulService());
        $sandbox->register('b', new StatefulService());
        $sandbox->unregister('a');

        self::assertSame(['b'], $sandbox->serviceIds);
    }

    #[Test]
    public function anUnregisteredServiceDoesNotStopTheOthersFromBeingRestored(): void
    {
        $sandbox = new RequestSandbox();
        $gone = new StatefulService(['x' => 1]);
        $kept = new StatefulService(['user' => null]);
        $sandbox->register('gone', $gone);
        $sandbox->register('kept', $kept);

        $snapshots = $sandbox->before();
        $sandbox->unregister('gone');
        $kept->state = ['user' => 'mallory'];
        $sandbox->after($snapshots);

        self::assertSame(['user' => null], $kept->state);
    }

    #[Test]
    public function theFirstFailureIsThePreviousException(): void
    {
        $sandbox = new RequestSandbox();
        $first = new LogicException('first');
        $sandbox->register('a', self::failingService($first));
        $sandbox->register('b', self::failingService(new LogicException('second')));

        try {
            $sandbox->after($sandbox->before());
            self::fail('RT_9430 expected');
        } catch (SandboxException $exception) {
            self::assertSame(['a', 'b'], $exception->serviceIds);
            self::assertSame($first, $exception->getPrevious());
        }
    }

    private static function failingService(LogicException $failure): Sandboxable
    {
        return new readonly class ($failure) implements Sandboxable {
            public function __construct(private LogicException $failure) {}

            public function snapshot(): SandboxSnapshot
            {
                return SandboxSnapshot::capture('failing', []);
            }

            public function restore(SandboxSnapshot $snapshot): void
            {
                throw $this->failure;
            }
        };
    }
}
