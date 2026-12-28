<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

use KaririCode\Contract\Exception\ExceptionInterface;
use KaririCode\Exception\ErrorCode;

// ── Exception: RuntimeException ──────────────────────────────────────
// Marker of every exception the package throws.
// ─────────────────────────────────────────────────────────────────────

/**
 * The marker every exception of kariricode/runtime implements, so one
 * `catch` covers the package, as the class of the same name did in 4.0.5;
 * each concrete exception also extends the kariricode/exception base of
 * exactly one kariricode/contract family and carries an RtCode case in
 * `$errorCode`.
 *
 * Preconditions: implemented only by the final exceptions of this
 * namespace.
 *
 * Thread-safety: an interface; no state.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Exception\RtCode;
 * use KaririCode\Runtime\Exception\RuntimeException;
 * use KaririCode\Runtime\ValueObject\ListenAddress;
 *
 * try {
 *     ListenAddress::fromString(':8080');
 * } catch (RuntimeException $refused) {
 *     assert($refused->errorCode === RtCode::InvalidListenAddress);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: ADR-008, ADR-010; KaririCode Specification 4.8.1 §8.4. ARFA
 * 1.3 P5: one catch point, coded failures.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/README.md
 *
 * @api
 */
interface RuntimeException extends ExceptionInterface
{
    /** The RtCode case of the failure; `getCode()` is its integer. */
    public ErrorCode $errorCode { get; }
}
