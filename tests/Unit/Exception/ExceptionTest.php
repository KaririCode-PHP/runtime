<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Exception;

use KaririCode\Contract\Exception\Runtime;
use KaririCode\Exception\ErrorCodeTable;
use KaririCode\Runtime\Exception\ContainerEntryException;
use KaririCode\Runtime\Exception\InvalidEnvironmentValueException;
use KaririCode\Runtime\Exception\InvalidListenAddressException;
use KaririCode\Runtime\Exception\InvalidWorkerSettingException;
use KaririCode\Runtime\Exception\ResponseNotSentException;
use KaririCode\Runtime\Exception\RtCode;
use KaririCode\Runtime\Exception\SandboxException;
use KaririCode\Runtime\Exception\UnknownDriverException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SandboxException::class)]
#[CoversClass(UnknownDriverException::class)]
#[CoversClass(InvalidEnvironmentValueException::class)]
#[CoversClass(InvalidWorkerSettingException::class)]
#[CoversClass(InvalidListenAddressException::class)]
#[CoversClass(ContainerEntryException::class)]
#[CoversClass(ResponseNotSentException::class)]
#[CoversClass(RtCode::class)]
final class ExceptionTest extends TestCase
{
    /**
     * E-047: a rejected value stays out of the message, as typed data.
     */
    #[Test]
    public function theRejectedValueIsTypedDataNotPartOfTheMessage(): void
    {
        $driver = UnknownDriverException::fromEnvironment('<script>');
        $variable = InvalidEnvironmentValueException::notABoolean(name: 'KARIRICODE_HTTP2', value: "on\nX-Injected: 1");

        self::assertSame('<script>', $driver->value);
        self::assertStringNotContainsString('<script>', $driver->getMessage());
        self::assertSame(['KARIRICODE_HTTP2', "on\nX-Injected: 1"], [$variable->name, $variable->value]);
        self::assertStringNotContainsString('X-Injected', $variable->getMessage());
        self::assertSame(['maxRequests', -1], [InvalidWorkerSettingException::negative(setting: 'maxRequests', value: -1)->setting, InvalidWorkerSettingException::negative(setting: 'maxRequests', value: -1)->value]);
        self::assertStringNotContainsString('-1', InvalidWorkerSettingException::negative(setting: 'maxRequests', value: -1)->getMessage());
        self::assertSame('[::1', InvalidListenAddressException::unterminatedIpv6('[::1')->listen);
        self::assertStringNotContainsString('[::1', InvalidListenAddressException::unterminatedIpv6('[::1')->getMessage());
    }

    #[Test]
    public function aRestoreFailureKeepsTheServicesAndTheFirstCause(): void
    {
        $cause = new LogicException('connection closed');
        $exception = SandboxException::restoreFailed(['tenant', 'auth'], $cause);

        self::assertSame(RtCode::SandboxRestoreFailed, $exception->errorCode);
        self::assertSame(['tenant', 'auth'], $exception->serviceIds);
        self::assertSame($cause, $exception->getPrevious());
        self::assertSame('[RT_9430] RequestSandbox could not restore "tenant", "auth"; the first failure is the previous exception', $exception->getMessage());
        self::assertStringNotContainsString('connection closed', $exception->getMessage());
    }

    #[Test]
    public function aRefusedResponseKeepsTheSizeOfItsContent(): void
    {
        $exception = ResponseNotSentException::refusedBySwoole(200_000);

        self::assertSame(RtCode::ResponseNotSent, $exception->errorCode);
        self::assertSame(200_000, $exception->contentLength);
        self::assertSame('[RT_9440] Swoole refused to send a response of 200000 bytes; its option output_buffer_size limits the size of a response', $exception->getMessage());
    }

    #[Test]
    public function identifiersAreQuotedWithControlCharactersEscaped(): void
    {
        $sandbox = SandboxException::restoreFailed(["tenant\r\nX-Injected: 1"], new LogicException());
        $entry = ContainerEntryException::unexpectedType("Psr\\Log\\LoggerInterface\nX-Injected: 1", 'string');

        self::assertStringContainsString('"tenant\r\nX-Injected: 1"', $sandbox->getMessage());
        self::assertStringNotContainsString("\n", $sandbox->getMessage());
        self::assertStringNotContainsString("\n", $entry->getMessage());
    }

    #[Test]
    public function rtCodeIsAValidCodeTableOfItsBlock(): void
    {
        $table = new ErrorCodeTable(RtCode::class);

        self::assertSame('RT', $table->prefix);
        self::assertSame([9400, 9499], [$table->block->first, $table->block->last]);
    }
}
