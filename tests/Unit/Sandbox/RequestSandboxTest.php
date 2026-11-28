<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Sandbox;

use KaririCode\Runtime\Exception\SandboxException;
use KaririCode\Runtime\Sandbox\RequestSandbox;
use KaririCode\Runtime\Tests\Fixture\StatefulService;
use PHPUnit\Framework\TestCase;

final class RequestSandboxTest extends TestCase
{
    public function testRestoresStateMutatedDuringTheRequest(): void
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

    public function testRestoresEveryServiceBeforeReportingFailures(): void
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

    public function testServiceUnregisteredDuringRequestIsSkipped(): void
    {
        $sandbox = new RequestSandbox();
        $service = new StatefulService(['x' => 1]);
        $sandbox->register('svc', $service);

        $snapshots = $sandbox->before();
        $sandbox->unregister('svc');
        $sandbox->after($snapshots);

        self::assertSame(0, $service->restores);
    }

    public function testServiceIdsIsAComputedView(): void
    {
        $sandbox = new RequestSandbox();
        $sandbox->register('a', new StatefulService());
        $sandbox->register('b', new StatefulService());
        $sandbox->unregister('a');

        self::assertSame(['b'], $sandbox->serviceIds);
    }
}
