<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

use KaririCode\Exception\CodeBlock;
use KaririCode\Exception\ErrorCode;

// ── Exception: RtCode ────────────────────────────────────────────────
// The error codes of the package: block 9400–9499, prefix RT.
// ─────────────────────────────────────────────────────────────────────

/**
 * The error codes of kariricode/runtime: block 9400–9499 of the ecosystem
 * registry under the prefix RT, so a log line that starts with `[RT_9401]`
 * names this package and one failure. Backed enum — ARFA 1.3 E-003
 * justification: the ErrorCode contract of kariricode/exception reads the
 * integer as `getCode()`.
 *
 * Error code ranges:
 *   9400-9409  Driver selection, environment and dependencies
 *              (ConfigurationException)
 *   9410-9419  Worker settings and the listen address
 *              (ConfigurationException)
 *   9420-9429  Container wiring (ContainerEntryException)
 *   9430-9439  Request sandbox (SandboxException)
 *   9440-9449  Response (ResponseNotSentException)
 *   9450-9499  reserved
 *
 * The 4.0.5 review numbered the same failures RT-9100 to RT-9130; the
 * block moved by +300 before the first release because 9100–9199 belongs
 * to kariricode/i18n (ADR-008).
 *
 * Preconditions: a code is stable API (registry rule 4): a case is never
 * renumbered and a retired value is never reused.
 *
 * Thread-safety: an enum; immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Exception\RtCode;
 *
 * assert(RtCode::DriverUnavailable->value === 9401);
 * assert(RtCode::prefix() === 'RT');
 * ```
 *
 * References: ADR-008; Spec V4.3.3 §8.4; the registry of record,
 * CODE-BLOCKS.md of kariricode/exception. ARFA 1.3 P5: stable,
 * machine-readable codes.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/CODE-BLOCKS.md
 *
 * @api
 */
enum RtCode: int implements ErrorCode
{
    case UnknownDriver = 9400;
    case DriverUnavailable = 9401;
    case InvalidEnvironmentValue = 9402;
    case MissingDependency = 9403;
    case InvalidWorkerSetting = 9410;
    case InvalidListenAddress = 9411;
    case UnexpectedContainerEntry = 9420;
    case SandboxRestoreFailed = 9430;
    case ResponseNotSent = 9440;

    #[\Override]
    public static function prefix(): string
    {
        return 'RT';
    }

    #[\Override]
    public static function block(): CodeBlock
    {
        return new CodeBlock(9400, 9499);
    }
}
