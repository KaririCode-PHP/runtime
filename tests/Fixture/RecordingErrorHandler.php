<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

use KaririCode\Contract\ErrorHandling\ErrorHandler;
use KaririCode\Contract\ErrorHandling\Incident;
use Throwable;

/**
 * Error handler that records what it is asked to do instead of replacing
 * PHP's handlers: how often it was installed and each failure reported.
 */
final class RecordingErrorHandler implements ErrorHandler
{
    public private(set) int $installations = 0;

    /** @var list<Throwable> */
    public private(set) array $reported = [];

    public function __construct(private readonly string $correlationId = 'req-42') {}

    #[\Override]
    public function install(): void
    {
        ++$this->installations;
    }

    #[\Override]
    public function report(Throwable $error): Incident
    {
        $this->reported[] = $error;

        return new ReportedFailure($this->correlationId);
    }
}
