<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

use KaririCode\Runtime\Contract\Sandboxable;
use KaririCode\Runtime\Core\Sandbox\SandboxSnapshot;
use RuntimeException;

final class StatefulService implements Sandboxable
{
    public int $restores = 0;

    /**
     * @param array<string, mixed> $state
     */
    public function __construct(
        public array $state = [],
        private readonly bool $failOnRestore = false,
        public bool $failOnSnapshot = false,
    ) {}

    public function snapshot(): SandboxSnapshot
    {
        if ($this->failOnSnapshot) {
            throw new RuntimeException('snapshot exploded');
        }

        return SandboxSnapshot::capture(self::class, $this->state);
    }

    public function restore(SandboxSnapshot $snapshot): void
    {
        ++$this->restores;

        if ($this->failOnRestore) {
            throw new RuntimeException('restore exploded');
        }

        $this->state = $snapshot->state;
    }
}
