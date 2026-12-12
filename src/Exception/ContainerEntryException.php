<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

use KaririCode\Exception\ContainerException;

// ── Exception: ContainerEntryException ───────────────────────────────
// A container entry of the wrong type (9420–9429).
// ─────────────────────────────────────────────────────────────────────

/**
 * Rejects a container wired with the wrong service: RuntimeFactory asks
 * for WorkerConfig, LoggerInterface and RequestSandbox by their class
 * names, and an entry bound to anything else fails at boot instead of as
 * a TypeError deeper in the runtime.
 *
 * Preconditions: built only through its named constructor; the identifier
 * is a class name of this package or PSR-3 and the type comes from
 * get_debug_type(), so neither needs quoting.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     try {
 *         $runtime = (new RuntimeFactory())($container);
 *     } catch (ContainerEntryException $e) {
 *         $miswired = $e->errorCode === RtCode::UnexpectedContainerEntry;
 *     }
 *
 * References: ADR-004, ADR-008; Spec V4.3.3 §8.4 (ContainerFailure
 * family). ARFA 1.3 P5: coded failures.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/README.md
 *
 * @api
 */
final class ContainerEntryException extends ContainerException implements RuntimeException
{
    public static function unexpectedType(string $id, string $type): self
    {
        return new self(RtCode::UnexpectedContainerEntry, "Container entry {$id} resolved to {$type}, not an instance of that class");
    }
}
