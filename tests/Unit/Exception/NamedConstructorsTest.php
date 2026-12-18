<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Unit\Exception;

use KaririCode\Contract\Exception\Configuration;
use KaririCode\Contract\Exception\ContainerFailure;
use KaririCode\Runtime\Exception\ContainerEntryException;
use KaririCode\Runtime\Exception\DriverUnavailableException;
use KaririCode\Runtime\Exception\InvalidEnvironmentValueException;
use KaririCode\Runtime\Exception\InvalidListenAddressException;
use KaririCode\Runtime\Exception\InvalidWorkerSettingException;
use KaririCode\Runtime\Exception\MissingDependencyException;
use KaririCode\Runtime\Exception\RtCode;
use KaririCode\Runtime\Exception\RuntimeException;
use KaririCode\Runtime\Exception\UnknownDriverException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Each named constructor of each final exception: its code, its family,
 * its message and its typed data (KaririCode Specification 4.8.1 §8.4,
 * ADR-010). A message states the rule and repeats no value it was given
 * (E-047).
 */
#[CoversClass(UnknownDriverException::class)]
#[CoversClass(DriverUnavailableException::class)]
#[CoversClass(InvalidEnvironmentValueException::class)]
#[CoversClass(MissingDependencyException::class)]
#[CoversClass(InvalidWorkerSettingException::class)]
#[CoversClass(InvalidListenAddressException::class)]
#[CoversClass(ContainerEntryException::class)]
#[CoversClass(RtCode::class)]
final class NamedConstructorsTest extends TestCase
{
    /** @return iterable<string, array{\Closure(): RuntimeException, RtCode, class-string, string, array<string, mixed>}> */
    public static function constructors(): iterable
    {
        yield 'UnknownDriverException::fromEnvironment' => [static fn(): RuntimeException => UnknownDriverException::fromEnvironment(value: 'apache'), RtCode::UnknownDriver, Configuration::class, '[RT_9400] KARIRICODE_RUNTIME_DRIVER names no runtime driver; expected frankenphp, roadrunner, swoole or phpfpm.', ['value' => 'apache']];
        yield 'DriverUnavailableException::frankenPhpWorker' => [static fn(): RuntimeException => DriverUnavailableException::frankenPhpWorker(), RtCode::DriverUnavailable, Configuration::class, '[RT_9401] Runtime driver "frankenphp" is not available: it requires FrankenPHP worker mode (FRANKENPHP_WORKER) plus kariricode/http.', ['driver' => 'frankenphp']];
        yield 'DriverUnavailableException::frankenPhpSapi' => [static fn(): RuntimeException => DriverUnavailableException::frankenPhpSapi(), RtCode::DriverUnavailable, Configuration::class, '[RT_9401] Runtime driver "frankenphp" is not available: it requires the FrankenPHP SAPI (frankenphp_handle_request() is undefined).', ['driver' => 'frankenphp']];
        yield 'DriverUnavailableException::roadRunnerHttp' => [static fn(): RuntimeException => DriverUnavailableException::roadRunnerHttp(), RtCode::DriverUnavailable, Configuration::class, '[RT_9401] Runtime driver "roadrunner" is not available: it requires RR_MODE=http (set by RoadRunner) plus spiral/roadrunner-http and kariricode/http.', ['driver' => 'roadrunner']];
        yield 'DriverUnavailableException::roadRunnerNotHttp' => [static fn(): RuntimeException => DriverUnavailableException::roadRunnerNotHttp(), RtCode::DriverUnavailable, Configuration::class, '[RT_9401] Runtime driver "roadrunner" is not available: it requires an HTTP worker (RR_MODE=http); this runtime serves the http plugin only.', ['driver' => 'roadrunner']];
        yield 'DriverUnavailableException::swoole' => [static fn(): RuntimeException => DriverUnavailableException::swoole(), RtCode::DriverUnavailable, Configuration::class, '[RT_9401] Runtime driver "swoole" is not available: it requires ext-swoole or ext-openswoole plus kariricode/http.', ['driver' => 'swoole']];
        yield 'DriverUnavailableException::phpFpm' => [static fn(): RuntimeException => DriverUnavailableException::phpFpm(), RtCode::DriverUnavailable, Configuration::class, '[RT_9401] Runtime driver "phpfpm" is not available: it requires kariricode/http.', ['driver' => 'phpfpm']];
        yield 'InvalidEnvironmentValueException::notAnInteger' => [static fn(): RuntimeException => InvalidEnvironmentValueException::notAnInteger(name: 'KARIRICODE_RUNTIME_WORKERS', value: 'apache'), RtCode::InvalidEnvironmentValue, Configuration::class, '[RT_9402] Environment variable "KARIRICODE_RUNTIME_WORKERS" is malformed: expected an integer.', ['name' => 'KARIRICODE_RUNTIME_WORKERS', 'value' => 'apache']];
        yield 'InvalidEnvironmentValueException::notABoolean' => [static fn(): RuntimeException => InvalidEnvironmentValueException::notABoolean(name: 'KARIRICODE_RUNTIME_WORKERS', value: 'apache'), RtCode::InvalidEnvironmentValue, Configuration::class, '[RT_9402] Environment variable "KARIRICODE_RUNTIME_WORKERS" is malformed: expected a boolean (true/false, 1/0, on/off, yes/no).', ['name' => 'KARIRICODE_RUNTIME_WORKERS', 'value' => 'apache']];
        yield 'MissingDependencyException::httpMessages' => [static fn(): RuntimeException => MissingDependencyException::httpMessages(), RtCode::MissingDependency, Configuration::class, '[RT_9403] "kariricode/http" is required for PSR-7 messages; install it with composer require kariricode/http.', ['package' => 'kariricode/http']];
        yield 'InvalidWorkerSettingException::belowOne' => [static fn(): RuntimeException => InvalidWorkerSettingException::belowOne(setting: 'maxRequests', value: -1), RtCode::InvalidWorkerSetting, Configuration::class, '[RT_9410] WorkerConfig setting "maxRequests" is out of range: expected at least 1.', ['setting' => 'maxRequests', 'value' => -1]];
        yield 'InvalidWorkerSettingException::negative' => [static fn(): RuntimeException => InvalidWorkerSettingException::negative(setting: 'maxRequests', value: -1), RtCode::InvalidWorkerSetting, Configuration::class, '[RT_9410] WorkerConfig setting "maxRequests" is out of range: expected 0 or more.', ['setting' => 'maxRequests', 'value' => -1]];
        yield 'InvalidListenAddressException::unterminatedIpv6' => [static fn(): RuntimeException => InvalidListenAddressException::unterminatedIpv6(listen: '[::1:8080'), RtCode::InvalidListenAddress, Configuration::class, '[RT_9411] Listen address is malformed: unterminated IPv6 literal.', ['listen' => '[::1:8080']];
        yield 'InvalidListenAddressException::textAfterIpv6' => [static fn(): RuntimeException => InvalidListenAddressException::textAfterIpv6(listen: '[::1:8080'), RtCode::InvalidListenAddress, Configuration::class, '[RT_9411] Listen address is malformed: unexpected text after the IPv6 literal.', ['listen' => '[::1:8080']];
        yield 'InvalidListenAddressException::missingHost' => [static fn(): RuntimeException => InvalidListenAddressException::missingHost(listen: '[::1:8080'), RtCode::InvalidListenAddress, Configuration::class, '[RT_9411] Listen address is malformed: missing host.', ['listen' => '[::1:8080']];
        yield 'InvalidListenAddressException::portOutOfRange' => [static fn(): RuntimeException => InvalidListenAddressException::portOutOfRange(listen: '[::1:8080'), RtCode::InvalidListenAddress, Configuration::class, '[RT_9411] Listen address is malformed: the port must be an integer from 1 to 65535.', ['listen' => '[::1:8080']];
        yield 'ContainerEntryException::unexpectedType' => [static fn(): RuntimeException => ContainerEntryException::unexpectedType(id: 'Psr\\Log\\LoggerInterface', type: 'string'), RtCode::UnexpectedContainerEntry, ContainerFailure::class, '[RT_9420] Container entry "Psr\\\\Log\\\\LoggerInterface" resolved to string, not an instance of that class.', ['id' => 'Psr\\Log\\LoggerInterface', 'type' => 'string']];
    }

    /**
     * @param \Closure(): RuntimeException $build
     * @param class-string $family
     * @param array<string, mixed> $data
     */
    #[Test]
    #[DataProvider('constructors')]
    public function eachNamedConstructorCarriesItsCodeFamilyMessageAndData(\Closure $build, RtCode $code, string $family, string $message, array $data): void
    {
        $exception = $build();

        self::assertInstanceOf($family, $exception);
        self::assertSame($code, $exception->errorCode);
        self::assertSame($code->value, $exception->getCode());
        self::assertSame($message, $exception->getMessage());

        foreach ($data as $property => $value) {
            self::assertSame($value, (new ReflectionProperty($exception, $property))->getValue($exception), $property);
        }
    }
}
