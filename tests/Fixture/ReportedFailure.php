<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

use KaririCode\Contract\ErrorHandling\Incident;

/** Incident of the fixture error handlers: a readonly property satisfies the contract's. */
final readonly class ReportedFailure implements Incident
{
    public function __construct(public string $correlationId) {}
}
