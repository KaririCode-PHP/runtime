<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Exception;

use Closure;
use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\ContainerFailure;
use KaririCode\Contract\Exception\Runtime;
use KaririCode\Exception\ErrorCodeTable;
use KaririCode\Runtime\Exception\ConfigurationException;
use KaririCode\Runtime\Exception\ContainerEntryException;
use KaririCode\Runtime\Exception\RtCode;
use KaririCode\Runtime\Exception\RuntimeException;
use KaririCode\Runtime\Exception\SandboxException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExceptionTest extends TestCase
{
    /**
     * Every factory, with its code, its family and its whole message.
     *
     * @return iterable<string, array{0: Closure(): RuntimeException, 1: RtCode, 2: class-string, 3: string}>
     */
    public static function factories(): iterable
    {
        yield 'unknownDriver' => [
            static fn(): RuntimeException => ConfigurationException::unknownDriver('nginx'),
            RtCode::UnknownDriver,
            Configuration::class,
            'KARIRICODE_RUNTIME_DRIVER names no runtime driver; expected frankenphp, roadrunner, swoole or phpfpm',
        ];
        yield 'driverUnavailable' => [
            static fn(): RuntimeException => ConfigurationException::driverUnavailable('swoole', 'ext-swoole or ext-openswoole'),
            RtCode::DriverUnavailable,
            Configuration::class,
            'Runtime driver "swoole" is not available: it requires ext-swoole or ext-openswoole',
        ];
        yield 'invalidEnvironmentValue' => [
            static fn(): RuntimeException => ConfigurationException::invalidEnvironmentValue('KARIRICODE_MAX_REQUESTS', 'many', 'an integer'),
            RtCode::InvalidEnvironmentValue,
            Configuration::class,
            'Environment variable "KARIRICODE_MAX_REQUESTS" is malformed: expected an integer',
        ];
        yield 'missingDependency' => [
            static fn(): RuntimeException => ConfigurationException::missingDependency('kariricode/http', 'PSR-7 messages'),
            RtCode::MissingDependency,
            Configuration::class,
            '"kariricode/http" is required for PSR-7 messages; install it with composer require kariricode/http',
        ];
        yield 'invalidWorkerSetting' => [
            static fn(): RuntimeException => ConfigurationException::invalidWorkerSetting('workers', 'at least 1', 0),
            RtCode::InvalidWorkerSetting,
            Configuration::class,
            'WorkerConfig setting "workers" is out of range: expected at least 1',
        ];
        yield 'invalidListenAddress' => [
            static fn(): RuntimeException => ConfigurationException::invalidListenAddress('missing host', ':8000'),
            RtCode::InvalidListenAddress,
            Configuration::class,
            'Listen address is malformed: missing host',
        ];
        yield 'unexpectedType' => [
            static fn(): RuntimeException => ContainerEntryException::unexpectedType('Psr\\Log\\LoggerInterface', 'string'),
            RtCode::UnexpectedContainerEntry,
            ContainerFailure::class,
            'Container entry Psr\\Log\\LoggerInterface resolved to string, not an instance of that class',
        ];
        yield 'restoreFailed' => [
            static fn(): RuntimeException => SandboxException::restoreFailed(['tenant', 'auth'], new LogicException('closed')),
            RtCode::SandboxRestoreFailed,
            Runtime::class,
            'RequestSandbox could not restore "tenant", "auth"; the first failure is the previous exception',
        ];
    }

    /**
     * @param Closure(): RuntimeException $factory
     * @param class-string $family
     */
    #[DataProvider('factories')]
    public function testFactoryProducesCodeFamilyAndMessage(Closure $factory, RtCode $code, string $family, string $message): void
    {
        $exception = $factory();

        self::assertSame($code, $exception->errorCode);
        self::assertSame($code->value, $exception->getCode());
        self::assertInstanceOf($family, $exception);
        self::assertSame(sprintf('[RT_%d] %s', $code->value, $message), $exception->getMessage());
    }

    /**
     * E-047: a rejected value stays out of the message, in $subject.
     */
    public function testTheRejectedValueIsTheSubjectNotPartOfTheMessage(): void
    {
        $driver = ConfigurationException::unknownDriver('<script>');
        $variable = ConfigurationException::invalidEnvironmentValue('KARIRICODE_HTTP2', "on\nX-Injected: 1", 'a boolean');

        self::assertSame('<script>', $driver->subject);
        self::assertStringNotContainsString('<script>', $driver->getMessage());
        self::assertSame("on\nX-Injected: 1", $variable->subject);
        self::assertStringNotContainsString('X-Injected', $variable->getMessage());
        self::assertSame('-1', ConfigurationException::invalidWorkerSetting('maxRequests', '0 or more', -1)->subject);
        self::assertSame('[::1', ConfigurationException::invalidListenAddress('unterminated IPv6 literal', '[::1')->subject);
    }

    public function testFailuresThatRejectNoValueHaveNoSubject(): void
    {
        self::assertNull(ConfigurationException::driverUnavailable('roadrunner', 'RR_MODE=http')->subject);
        self::assertNull(ConfigurationException::missingDependency('kariricode/http-server', 'server requests')->subject);
    }

    public function testARestoreFailureKeepsTheServicesAndTheFirstCause(): void
    {
        $cause = new LogicException('connection closed');
        $exception = SandboxException::restoreFailed(['tenant', 'auth'], $cause);

        self::assertSame(['tenant', 'auth'], $exception->serviceIds);
        self::assertSame($cause, $exception->getPrevious());
        self::assertStringNotContainsString('connection closed', $exception->getMessage());
    }

    public function testServiceIdentifiersAreQuotedWithControlCharactersEscaped(): void
    {
        $exception = SandboxException::restoreFailed(["tenant\r\nX-Injected: 1"], new LogicException());

        self::assertStringContainsString('"tenant\r\nX-Injected: 1"', $exception->getMessage());
        self::assertStringNotContainsString("\n", $exception->getMessage());
    }

    public function testRtCodeIsAValidCodeTableOfItsBlock(): void
    {
        $table = new ErrorCodeTable(RtCode::class);

        self::assertSame('RT', $table->prefix);
        self::assertSame([9400, 9499], [$table->block->first, $table->block->last]);
    }
}
