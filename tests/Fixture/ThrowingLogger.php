<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/** A logger whose sink is gone, such as a full disk: every record throws. */
final class ThrowingLogger extends AbstractLogger
{
    public int $attempts = 0;

    /**
     * @param array<array-key, mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        ++$this->attempts;

        throw new RuntimeException('cannot write to the sink of tenant acme');
    }
}
