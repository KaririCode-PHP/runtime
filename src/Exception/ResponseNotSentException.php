<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;

// ── Exception: ResponseNotSentException ──────────────────────────────
// A response that the server refused to send (code 9440).
// ─────────────────────────────────────────────────────────────────────

/**
 * A response whose content the server refused, although the client was
 * still there: Swoole refuses one larger than its option
 * `output_buffer_size`. SwooleDriver throws it, so the request counts as
 * failed and the failure is logged. The client may have the status and the
 * headers already, with no body.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-010): a kariricode/contract Runtime failure, code RT_9440
 * (RtCode::ResponseNotSent).
 *
 * Preconditions: built only by its named constructor.
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Exception\ResponseNotSentException;
 * use KaririCode\Runtime\Exception\RtCode;
 *
 * $failure = ResponseNotSentException::refusedBySwoole(200_000);
 *
 * assert($failure->errorCode === RtCode::ResponseNotSent && $failure->contentLength === 200_000);
 * ```
 *
 * References: ADR-008, ADR-010; SPEC-001 §8. ARFA 1.3 P5: coded failures.
 *
 * @see https://wiki.swoole.com/en/#/server/setting?id=output_buffer_size
 *
 * @api
 */
final class ResponseNotSentException extends RuntimeBase implements RuntimeException
{
    /** The bytes of the content that was refused. */
    public readonly int $contentLength;

    private function __construct(string $message, int $contentLength)
    {
        parent::__construct(errorCode: RtCode::ResponseNotSent, message: $message);
        $this->contentLength = $contentLength;
    }

    public static function refusedBySwoole(int $contentLength): self
    {
        return new self("Swoole refused to send a response of {$contentLength} bytes; its option output_buffer_size limits the size of a response", $contentLength);
    }
}
