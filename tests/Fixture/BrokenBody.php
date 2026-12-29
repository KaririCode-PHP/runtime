<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * The body of a response whose source fails while it is sent, such as a
 * database cursor that loses its connection: it gives one chunk, and every
 * later read throws.
 */
final class BrokenBody implements StreamInterface
{
    private bool $chunkGiven = false;

    public function __construct(private readonly string $chunk) {}

    #[\Override]
    public function read(int $length): string
    {
        if ($this->chunkGiven) {
            throw new RuntimeException('the stream failed');
        }

        $this->chunkGiven = true;

        return $this->chunk;
    }

    #[\Override]
    public function getContents(): string
    {
        return $this->read(0) . $this->read(0);
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->getContents();
    }

    #[\Override]
    public function isReadable(): bool
    {
        return true;
    }

    #[\Override]
    public function eof(): bool
    {
        return false;
    }

    #[\Override]
    public function isSeekable(): bool
    {
        return false;
    }

    #[\Override]
    public function isWritable(): bool
    {
        return false;
    }

    #[\Override]
    public function getSize(): ?int
    {
        return null;
    }

    #[\Override]
    public function close(): void {}

    #[\Override]
    public function detach()
    {
        return null;
    }

    #[\Override]
    public function tell(): int
    {
        return 0;
    }

    #[\Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('not seekable');
    }

    #[\Override]
    public function rewind(): void
    {
        throw new RuntimeException('not seekable');
    }

    #[\Override]
    public function write(string $string): int
    {
        throw new RuntimeException('not writable');
    }

    #[\Override]
    public function getMetadata(?string $key = null): mixed
    {
        return null;
    }
}
