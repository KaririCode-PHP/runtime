<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Core\Sandbox;

use KaririCode\Runtime\Contract\Sandboxable;
use KaririCode\Runtime\Exception\SandboxException;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Core\Sandbox\SandboxSnapshot;
use KaririCode\Runtime\Tests\Fixture\StatefulService;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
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

    #[Group('fail-closed')]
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

    #[Group('fail-closed')]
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

    #[Test]
    public function aServiceRegisteredDuringTheRequestIsRestoredAfterIt(): void
    {
        // Regression: v6.2.0 left it untouched, and before() then took the
        // tenant of this request as the clean state of every later one.
        $sandbox = new RequestSandbox();
        $service = new StatefulService(['tenant' => null]);

        $snapshots = $sandbox->before();
        $sandbox->register('tenant', $service);
        $service->state = ['tenant' => 'acme'];
        $sandbox->after($snapshots);

        self::assertSame(['tenant' => null], $service->state);
    }

    #[Test]
    public function theRequestsAfterALateRegistrationStartFromTheStateAtRegistration(): void
    {
        $sandbox = new RequestSandbox();
        $service = new StatefulService(['tenant' => null]);
        $serve = static function (string $tenant, bool $registers) use ($sandbox, $service): mixed {
            $snapshots = $sandbox->before();

            if ($registers) {
                $sandbox->register('tenant', $service);
            }

            $start = $service->state['tenant'];
            $service->state = ['tenant' => $tenant];
            $sandbox->after($snapshots);

            return $start;
        };

        self::assertNull($serve('acme', true));
        self::assertNull($serve('globex', false));
        self::assertNull($serve('initech', false));
    }

    #[Test]
    public function aServiceReplacedDuringTheRequestGetsTheStateCapturedBeforeIt(): void
    {
        $sandbox = new RequestSandbox();
        $original = new StatefulService(['tenant' => null]);
        $replacement = new StatefulService(['tenant' => 'acme']);
        $sandbox->register('tenant', $original);

        $snapshots = $sandbox->before();
        $sandbox->register('tenant', $replacement);
        $sandbox->after($snapshots);

        self::assertSame(['tenant' => null], $replacement->state);
        self::assertSame(0, $original->restores);
    }

    #[Test]
    public function registeringALateServiceAgainKeepsItsFirstState(): void
    {
        $sandbox = new RequestSandbox();
        $service = new StatefulService(['tenant' => null]);

        $snapshots = $sandbox->before();
        $sandbox->register('tenant', $service);
        $service->state = ['tenant' => 'acme'];
        $sandbox->unregister('tenant');
        $sandbox->register('tenant', $service);
        $sandbox->after($snapshots);

        self::assertSame(['tenant' => null], $service->state);
    }

    #[Test]
    public function aLateServiceUnregisteredDuringTheRequestIsSkipped(): void
    {
        $sandbox = new RequestSandbox();
        $service = new StatefulService(['tenant' => null]);

        $snapshots = $sandbox->before();
        $sandbox->register('tenant', $service);
        $sandbox->unregister('tenant');
        $sandbox->after($snapshots);

        self::assertSame(0, $service->restores);
    }

    #[Group('fail-closed')]
    #[Test]
    public function aFailingRestoreStillRestoresTheServicesRegisteredDuringTheRequest(): void
    {
        $sandbox = new RequestSandbox();
        $early = new StatefulService(['user' => null]);
        $late = new StatefulService(['tenant' => null]);
        $sandbox->register('early-broken', new StatefulService([], failOnRestore: true));
        $sandbox->register('early', $early);

        $snapshots = $sandbox->before();
        $sandbox->register('late-broken', new StatefulService([], failOnRestore: true));
        $sandbox->register('late', $late);
        $early->state = ['user' => 'mallory'];
        $late->state = ['tenant' => 'acme'];

        try {
            $sandbox->after($snapshots);
            self::fail('RT_9430 expected');
        } catch (SandboxException $exception) {
            self::assertSame(['early-broken', 'late-broken'], $exception->serviceIds);
        }

        self::assertSame(['user' => null], $early->state);
        self::assertSame(['tenant' => null], $late->state);
    }

    #[Group('fail-closed')]
    #[Test]
    public function aServiceWhoseStateCannotBeCapturedIsNotRegistered(): void
    {
        $sandbox = new RequestSandbox();
        $snapshots = $sandbox->before();

        try {
            $sandbox->register('unreadable', self::unreadableService(new LogicException('no snapshot')));
            self::fail('the failure of snapshot() propagates');
        } catch (LogicException $exception) {
            self::assertSame('no snapshot', $exception->getMessage());
        }

        $sandbox->after($snapshots);
        self::assertSame([], $sandbox->serviceIds);
    }

    #[Test]
    public function noSnapshotOutlivesTheRequest(): void
    {
        $sandbox = new RequestSandbox();
        $late = new StatefulService(['tenant' => null]);

        $snapshots = $sandbox->before();
        $sandbox->register('tenant', $late);
        $sandbox->after($snapshots);

        // Between requests: a new clean state, which no later after() overwrites.
        $late->state = ['tenant' => 'default'];
        $betweenRequests = new StatefulService(['locale' => 'en']);
        $sandbox->register('locale', $betweenRequests);
        $sandbox->after([]);

        self::assertSame(['tenant' => 'default'], $late->state);
        self::assertSame(1, $late->restores);
        self::assertSame(0, $betweenRequests->restores);
    }

    #[Test]
    public function aRequestThatNeverEndedLeavesNoSnapshotToTheNextOne(): void
    {
        $sandbox = new RequestSandbox();
        $service = new StatefulService(['tenant' => null]);

        $sandbox->before();
        $sandbox->register('tenant', $service);
        $sandbox->before();
        $sandbox->after([]);

        self::assertSame(0, $service->restores);
    }

    private static function unreadableService(LogicException $failure): Sandboxable
    {
        return new readonly class ($failure) implements Sandboxable {
            public function __construct(private LogicException $failure) {}

            public function snapshot(): SandboxSnapshot
            {
                throw $this->failure;
            }

            public function restore(SandboxSnapshot $snapshot): void {}
        };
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
