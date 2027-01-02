<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Conformance;

use KaririCode\Exception\ErrorCodeTable;
use KaririCode\Runtime\Exception\RtCode;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * RtCode against the ecosystem registry of record, CODE-BLOCKS.md of
 * kariricode/exception, read from the installed package (ADR-008).
 */
#[CoversNothing]
final class CodeBlockRegistryTest extends TestCase
{
    private const string REGISTRY = __DIR__ . '/../../vendor/kariricode/exception/CODE-BLOCKS.md';

    #[Test]
    public function rtCodeIsAValidCodeTable(): void
    {
        $table = new ErrorCodeTable(RtCode::class);

        self::assertSame('RT', $table->prefix);
        self::assertSame([9400, 9499], [$table->block->first, $table->block->last]);
    }

    #[Test]
    public function theRegistryGivesThisPackageItsBlockAndPrefix(): void
    {
        $registry = file(self::REGISTRY, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($registry);
        $rows = array_values(array_filter(
            $registry,
            static fn(string $line): bool => str_contains($line, '| kariricode/runtime |'),
        ));

        // kariricode/exception records the claim from 2.0.3 on, the lowest
        // version composer.json allows; the block becomes released with this
        // package's first tag.
        self::assertCount(1, $rows, 'one block for kariricode/runtime');
        self::assertMatchesRegularExpression('/\A\| 9400–9499 \| RT \| kariricode\/runtime \| (released|claimed) \|/u', $rows[0]);
    }

    #[Test]
    public function codesFollowTheDocumentedLayout(): void
    {
        $ranges = [
            'driver selection, environment and dependencies' => [9400, 9409],
            'worker settings and the listen address' => [9410, 9419],
            'container wiring' => [9420, 9429],
            'request sandbox' => [9430, 9439],
            'response' => [9440, 9449],
        ];

        foreach (RtCode::cases() as $case) {
            $inRange = array_filter($ranges, static fn(array $range): bool => $case->value >= $range[0] && $case->value <= $range[1]);
            self::assertCount(1, $inRange, $case->name . ' sits in a documented range');
        }
    }
}
