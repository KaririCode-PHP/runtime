<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Core\Driver;

use KaririCode\Runtime\Core\Driver\PhpFpmDriver;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\WorkerEvent;
use KaririCode\Runtime\Core\Http\HttpMessageFactory;
use KaririCode\Runtime\Core\Lifecycle\WorkerLifecycle;
use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
use KaririCode\Runtime\Tests\Fixture\CallbackHandler;
use KaririCode\Runtime\Tests\Fixture\RecordingHook;
use KaririCode\Runtime\Tests\Fixture\RecordingLogger;
use KaririCode\Runtime\Tests\Fixture\SapiHeaders;
use LogicException;
use KaririCode\Http\Core\Message\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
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

    #[Test]
    public function aReportedFailureEmitsTheIncidentHeader(): void
    {
        $lifecycle = new WorkerLifecycle();
        $lifecycle->useErrorHandler(new \KaririCode\Runtime\Tests\Fixture\RecordingErrorHandler('sapi-7'));
        $this->driver = new PhpFpmDriver(new RequestSandbox(), $lifecycle, new HttpMessageFactory());
        SapiHeaders::record();
        ob_start();

        try {
            $this->driver->serve(new CallbackHandler(static fn() => throw new LogicException('private')));
            self::assertContains(['X-Correlation-ID: sapi-7', true, 500], SapiHeaders::$headers);
        } finally {
            ob_end_clean();
            SapiHeaders::stop();
        }
    }

    #[Test]
    public function metricsAreZeroBeforeServing(): void
    {
        // Regression: v4.0.4 reported one handled request before any request.
        $metrics = $this->driver->metrics();

        self::assertSame(DriverType::PhpFpm, $metrics->driver);
        self::assertSame(0, $metrics->requestsHandled);
        self::assertSame(0, $metrics->requestsFailed);
    }

    #[Test]
    public function servesExactlyOneRequest(): void
    {
        $handler = new CallbackHandler(static fn() => new Response(200, '', [], \KaririCode\Http\Core\Message\Stream::fromString('hello')));

        ob_start();
        $this->driver->serve($handler);
        $output = (string) ob_get_clean();

        self::assertSame('hello', $output);
        self::assertCount(1, $handler->received);
        self::assertSame(1, $this->driver->metrics()->requestsHandled);
        self::assertSame(
            [WorkerEvent::Started, WorkerEvent::RequestBegin, WorkerEvent::RequestEnd, WorkerEvent::Stopping],
            $this->hook->events,
        );
    }

    #[Group('fail-closed')]
    #[Test]
    public function failureAnswersGeneric500AndLogsTheException(): void
    {
        $handler = new CallbackHandler(static fn() => throw new LogicException('SELECT * FROM secrets'));

        ob_start();
        $this->driver->serve($handler);
        $output = (string) ob_get_clean();

        self::assertSame('{"error":"Internal Server Error"}', $output);
        self::assertStringNotContainsString('secrets', $output);
        self::assertSame(1, $this->driver->metrics()->requestsFailed);
        self::assertCount(1, $this->logger->recordsAt(LogLevel::ERROR));
    }

    #[Test]
    public function availableWhenPsr7PackagesAreInstalled(): void
    {
        self::assertTrue(PhpFpmDriver::isAvailable());
    }
}
