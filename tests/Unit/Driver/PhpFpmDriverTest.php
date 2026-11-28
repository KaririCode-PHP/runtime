<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Driver;

use KaririCode\Runtime\Driver\PhpFpmDriver;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Http\HttpMessageFactory;
use KaririCode\Runtime\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Sandbox\RequestSandbox;
use KaririCode\Runtime\Tests\Fixture\CallbackHandler;
use KaririCode\Runtime\Tests\Fixture\RecordingHook;
use KaririCode\Runtime\Tests\Fixture\RecordingLogger;
use LogicException;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

final class PhpFpmDriverTest extends TestCase
{
    private RecordingHook $hook;

    private RecordingLogger $logger;

    private PhpFpmDriver $driver;

    protected function setUp(): void
    {
        $this->hook = new RecordingHook();
        $this->logger = new RecordingLogger();
        $lifecycle = new WorkerLifecycle($this->logger);
        $lifecycle->addHook($this->hook);
        $this->driver = new PhpFpmDriver(new RequestSandbox(), $lifecycle, new HttpMessageFactory());
    }

    public function testMetricsAreZeroBeforeServing(): void
    {
        // Regression: v4.0.4 reported one handled request before any request.
        $metrics = $this->driver->metrics();

        $this->assertSame(DriverType::PhpFpm, $metrics->driver);
        $this->assertSame(0, $metrics->requestsHandled);
        $this->assertSame(0, $metrics->requestsFailed);
    }

    public function testServesExactlyOneRequest(): void
    {
        $handler = new CallbackHandler(static fn () => new Response(200, [], 'hello'));

        ob_start();
        $this->driver->serve($handler);
        $output = (string) ob_get_clean();

        $this->assertSame('hello', $output);
        $this->assertCount(1, $handler->received);
        $this->assertSame(1, $this->driver->metrics()->requestsHandled);
        $this->assertSame(
            [WorkerEvent::Started, WorkerEvent::RequestBegin, WorkerEvent::RequestEnd, WorkerEvent::Stopping],
            $this->hook->events,
        );
    }

    public function testFailureAnswersGeneric500AndLogsTheException(): void
    {
        $handler = new CallbackHandler(static fn () => throw new LogicException('SELECT * FROM secrets'));

        ob_start();
        $this->driver->serve($handler);
        $output = (string) ob_get_clean();

        $this->assertSame('{"error":"Internal Server Error"}', $output);
        $this->assertStringNotContainsString('secrets', $output);
        $this->assertSame(1, $this->driver->metrics()->requestsFailed);
        $this->assertCount(1, $this->logger->recordsAt(LogLevel::ERROR));
    }

    public function testAvailableWhenPsr7PackagesAreInstalled(): void
    {
        $this->assertTrue(PhpFpmDriver::isAvailable());
    }
}
