<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

// ── Exception: ConfigurationException ────────────────────────────────
// The runtime configured wrong (codes 9400–9403, 9410, 9411).
// ─────────────────────────────────────────────────────────────────────

/**
 * The runtime configured wrong: an unknown or unavailable driver, an
 * environment variable of the wrong form, a missing package, a worker
 * setting out of range, a malformed listen address. The operator or the
 * application fixes it before the worker starts.
 *
 * Implemented by the final failures DriverUnavailableException (RT_9401),
 * InvalidEnvironmentValueException (RT_9402),
 * InvalidListenAddressException (RT_9411), InvalidWorkerSettingException
 * (RT_9410), MissingDependencyException (RT_9403), UnknownDriverException
 * (RT_9400). Since 6.0.0 it is an interface: each failure is its own final
 * class (ADR-010), and a catch of this name keeps working.
 *
 * Preconditions: implemented only by the final exceptions of this
 * namespace.
 *
 * Thread-safety: an interface.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Enum\DriverType;
 * use KaririCode\Runtime\Exception\ConfigurationException;
 * use KaririCode\Runtime\Exception\RtCode;
 * use KaririCode\Runtime\ValueObject\WorkerConfig;
 *
 * try {
 *     new WorkerConfig(DriverType::PhpFpm, workers: 0);
 * } catch (ConfigurationException $refused) {
 *     assert($refused->errorCode === RtCode::InvalidWorkerSetting);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-008, ADR-010.
 *
 * @see https://github.com/KaririCode-PHP/exception
 *
 * @api
 */
interface ConfigurationException extends RuntimeException {}
