<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Conformance;

use BackedEnum;
use FilesystemIterator;
use KaririCode\Runtime\Exception\ConfigurationException;
use KaririCode\Runtime\Exception\ContainerEntryException;
use KaririCode\Runtime\Exception\RtCode;
use KaririCode\Runtime\Exception\RuntimeException;
use KaririCode\Runtime\Exception\SandboxException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use SplFileInfo;

/**
 * ARFA 1.3 / Spec V4.0 checklist as executable rules (E-006: conformance
 * is measured, never self-assessed). Run with `composer test-conformance`.
 */
final class ArfaConformanceTest extends TestCase
{
    private const string NAMESPACE_ROOT = 'KaririCode\\Runtime\\';

    private const int MARKER_WIDTH = 72;

    // ── Rule 1 ───────────────────────────────────────────────────────────

    public function testEverySourceFileDeclaresStrictTypes(): void
    {
        foreach (self::sourceFiles() as $file) {
            self::assertStringContainsString('declare(strict_types=1);', self::read($file), $file);
        }
    }

    // ── Rule 2 ───────────────────────────────────────────────────────────

    public function testOneTypePerFileAtItsPsr4Path(): void
    {
        foreach (self::sourceFiles() as $file) {
            self::assertSame(1, self::countDeclaredTypes($file), "{$file} must declare exactly one type");
            self::assertTrue(self::typeExists(self::classNameOf($file)), "{$file} does not match its PSR-4 name");
        }
    }

    public function testEveryDirectoryIsAValidNamespaceSegment(): void
    {
        foreach (['src', 'tests'] as $root) {
            $directories = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(self::path($root), FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST,
            );

            foreach ($directories as $entry) {
                if ($entry instanceof SplFileInfo && $entry->isDir()) {
                    self::assertMatchesRegularExpression('/^[A-Z][A-Za-z0-9]*$/', $entry->getFilename(), $entry->getPathname());
                }
            }
        }
    }

    // ── Rule 3 ───────────────────────────────────────────────────────────

    public function testConcreteClassesAreFinal(): void
    {
        foreach (self::reflectedTypes() as $type) {
            if (!$type->isInterface() && !$type->isEnum() && !$type->isAbstract()) {
                self::assertTrue($type->isFinal(), "{$type->getName()} must be final");
            }
        }
    }

    // ── Rule 4 ───────────────────────────────────────────────────────────

    public function testValueObjectsAreReadonly(): void
    {
        foreach (self::reflectedTypes() as $type) {
            $isValueObject = str_contains($type->getName(), '\\ValueObject\\')
                || str_ends_with($type->getName(), '\\SandboxSnapshot');

            if ($isValueObject) {
                self::assertTrue($type->isReadOnly(), "{$type->getName()} must be a readonly class");
            }
        }
    }

    // ── Rule 5 ───────────────────────────────────────────────────────────

    public function testNoSerializationAntipatterns(): void
    {
        foreach (self::reflectedTypes() as $type) {
            foreach (['toArray', 'fromArray', 'jsonSerialize'] as $forbidden) {
                self::assertFalse($type->hasMethod($forbidden), "{$type->getName()}::{$forbidden}() is forbidden (E-001)");
            }
        }
    }

    // ── Rule 6 ───────────────────────────────────────────────────────────

    public function testNamingConventions(): void
    {
        foreach (self::reflectedTypes() as $type) {
            $short = $type->getShortName();

            if ($type->isInterface()) {
                self::assertStringEndsNotWith('Interface', $short, "{$short}: contracts carry no suffix");
            }

            self::assertDoesNotMatchRegularExpression('/(Manager|Helper|Util)s?$/', $short, "{$short}: vague name");
        }
    }

    // ── Rule 7 ───────────────────────────────────────────────────────────

    public function testBackedEnumsDocumentTheirE003Justification(): void
    {
        foreach (self::reflectedTypes() as $type) {
            if ($type->isEnum() && $type->implementsInterface(BackedEnum::class)) {
                $file = (string) $type->getFileName();
                self::assertStringContainsString('E-003', self::read($file), "{$type->getName()} needs an E-003 note");
            }
        }
    }

    // ── Rule 8 ───────────────────────────────────────────────────────────

    public function testSectionMarkersAreExactly72Columns(): void
    {
        foreach ([...self::sourceFiles(), ...self::phpFiles('tests')] as $file) {
            foreach (explode("\n", self::read($file)) as $number => $line) {
                $content = ltrim($line);

                if (preg_match('/^\/\/ ─/u', $content) === 1) {
                    $width = mb_strlen(rtrim($content));
                    self::assertSame(self::MARKER_WIDTH, $width, sprintf('%s:%d', $file, $number + 1));
                }
            }
        }
    }

    // ── Rule 9 ───────────────────────────────────────────────────────────

    public function testErrorCodesStayInsideTheAllocatedBlock(): void
    {
        $block = RtCode::block();

        foreach ([ConfigurationException::class, ContainerEntryException::class, SandboxException::class] as $class) {
            $factories = array_filter(
                (new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC),
                static fn(ReflectionMethod $method): bool => $method->isStatic() && $method->getDeclaringClass()->getName() === $class,
            );
            self::assertNotEmpty($factories, $class);

            foreach ($factories as $factory) {
                $exception = $factory->invokeArgs(null, self::syntheticArguments($factory));
                self::assertInstanceOf(RuntimeException::class, $exception);

                $code = $exception->getCode();
                self::assertTrue($block->contains($code), $factory->getName());
                self::assertStringStartsWith("[RT_{$code}] ", $exception->getMessage(), $factory->getName());
            }
        }
    }

    // ── Rule 10 ──────────────────────────────────────────────────────────

    public function testComposerDeclaresArfaConformance(): void
    {
        $composer = json_decode(self::read(self::path('composer.json')), true, flags: JSON_THROW_ON_ERROR);
        $extra = is_array($composer) ? ($composer['extra'] ?? null) : null;
        $kariricode = is_array($extra) ? ($extra['kariricode'] ?? null) : null;

        if (!is_array($kariricode)) {
            self::fail('composer.json must declare extra.kariricode (Spec V4.3.3 §29.3 G4, E-044)');
        }

        $arfa = $kariricode['arfa'] ?? null;
        self::assertIsArray($arfa);
        self::assertSame('1.3', $arfa['version'] ?? null);
        self::assertContains($arfa['level'] ?? null, [1, 2], 'ARFA 1.3 defines levels 1 and 2 only (E-009)');
        self::assertSame('4.3.3', $kariricode['spec'] ?? null);
    }

    // ── Rule 11 ──────────────────────────────────────────────────────────

    public function testNoStaticMutableState(): void
    {
        foreach (self::reflectedTypes() as $type) {
            self::assertSame([], $type->getProperties(ReflectionProperty::IS_STATIC), "{$type->getName()} holds static state");
        }
    }

    // ── Rule 12 ──────────────────────────────────────────────────────────

    public function testNoAccessorMethods(): void
    {
        foreach (self::reflectedTypes() as $type) {
            foreach ($type->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $type->getName()) {
                    continue; // inherited from PHP (e.g. Exception::getMessage)
                }

                self::assertDoesNotMatchRegularExpression(
                    '/^(get|set)[A-Z]/',
                    $method->getName(),
                    "{$type->getName()}::{$method->getName()}() — use asymmetric visibility or a get hook",
                );
            }
        }
    }

    // ── Discovery ────────────────────────────────────────────────────────

    /**
     * @return list<string>
     */
    private static function sourceFiles(): array
    {
        return self::phpFiles('src');
    }

    /**
     * @return list<string>
     */
    private static function phpFiles(string $root): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::path($root), FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $entry) {
            if ($entry instanceof SplFileInfo && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @return list<ReflectionClass<object>>
     */
    private static function reflectedTypes(): array
    {
        $types = [];

        foreach (self::sourceFiles() as $file) {
            $name = self::classNameOf($file);

            if (self::typeExists($name)) {
                /** @var class-string $name */
                $types[] = new ReflectionClass($name);
            }
        }

        return $types;
    }

    private static function classNameOf(string $file): string
    {
        $relative = substr($file, strlen(self::path('src')) + 1, -4);

        return self::NAMESPACE_ROOT . str_replace('/', '\\', $relative);
    }

    private static function typeExists(string $name): bool
    {
        return class_exists($name) || interface_exists($name) || enum_exists($name) || trait_exists($name);
    }

    private static function countDeclaredTypes(string $file): int
    {
        $tokens = token_get_all(self::read($file));
        $count = 0;
        $previous = null;

        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $isDeclaration = is_array($token) && in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true);
            $afterScopeOrNew = is_array($previous) && in_array($previous[0], [T_DOUBLE_COLON, T_NEW], true);

            if ($isDeclaration && !$afterScopeOrNew) {
                ++$count;
            }

            $previous = $token;
        }

        return $count;
    }

    /**
     * @return list<mixed>
     */
    private static function syntheticArguments(ReflectionMethod $method): array
    {
        $arguments = [];

        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            $name = $type instanceof ReflectionNamedType ? $type->getName() : 'string';

            $arguments[] = match ($name) {
                'array' => ['service'],
                'int' => 1,
                'string' => 'value',
                default => new \RuntimeException('cause'),
            };
        }

        return $arguments;
    }

    private static function path(string $relative): string
    {
        return dirname(__DIR__, 2) . '/' . $relative;
    }

    private static function read(string $file): string
    {
        $contents = file_get_contents($file);

        return is_string($contents) ? $contents : '';
    }
}
