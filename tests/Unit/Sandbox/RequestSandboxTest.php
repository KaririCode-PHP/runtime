<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Sandbox;

use KaririCode\Runtime\Exception\RuntimeException;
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

        $this->assertSame(['tenant' => null], $service->state);
        $this->assertSame(1, $sandbox->cyclesCompleted);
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
            $this->fail('RT-9130 expected');
        } catch (RuntimeException $exception) {
            $this->assertSame(9130, $exception->getCode());
            $this->assertStringContainsString("'broken'", $exception->getMessage());
            $this->assertNotNull($exception->getPrevious());
        }

        $this->assertSame(['user' => null], $healthy->state);
        $this->assertSame(1, $sandbox->cyclesCompleted);
    }

    public function testServiceUnregisteredDuringRequestIsSkipped(): void
    {
        $sandbox = new RequestSandbox();
        $service = new StatefulService(['x' => 1]);
        $sandbox->register('svc', $service);

        $snapshots = $sandbox->before();
        $sandbox->unregister('svc');
        $sandbox->after($snapshots);

        $this->assertSame(0, $service->restores);
    }

    public function testServiceIdsIsAComputedView(): void
    {
        $sandbox = new RequestSandbox();
        $sandbox->register('a', new StatefulService());
        $sandbox->register('b', new StatefulService());
        $sandbox->unregister('a');

        $this->assertSame(['b'], $sandbox->serviceIds);
    }
}
