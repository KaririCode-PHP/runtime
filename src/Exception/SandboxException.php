<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

use KaririCode\Exception\RuntimeException as RuntimeBase;
use Throwable;

// ── Exception: SandboxException ──────────────────────────────────────
// Request state that could not be restored (9430–9439).
// ─────────────────────────────────────────────────────────────────────

/**
 * Ends the worker after a request whose state could not be restored:
 * `RequestSandbox::after()` restores every registered service, then
 * raises this exception naming each one whose `restore()` failed, so the
 * next request never sees the previous one's state (ADR-002).
 *
 * Preconditions: built only through its named constructor, with at least
 * one service identifier; identifiers come from the application's
 * registrations.
 *
 * Thread-safety: immutable once built.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Contract\Sandboxable;
 * use KaririCode\Runtime\Core\Sandbox\RequestSandbox;
 * use KaririCode\Runtime\Core\Sandbox\SandboxSnapshot;
 * use KaririCode\Runtime\Exception\SandboxException;
 *
 * $cart = new class implements Sandboxable {
 *     public function snapshot(): SandboxSnapshot
 *     {
 *         return SandboxSnapshot::capture('cart', []);
 *     }
 *
 *     public function restore(SandboxSnapshot $snapshot): void
 *     {
 *         throw new LogicException('Cannot empty the cart.');
 *     }
 * };
 * $sandbox = new RequestSandbox();
 * $sandbox->register('cart', $cart);
 *
 * try {
 *     $sandbox->after($sandbox->before());
 * } catch (SandboxException $refused) {
 *     assert($refused->serviceIds === ['cart']
 *         && $refused->getPrevious()?->getMessage() === 'Cannot empty the cart.');
 * }
 * assert(isset($refused));
 * ```
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-010): a kariricode/contract Runtime failure, code RT_9430.
 *
 * References: ADR-002, ADR-008, ADR-010; KaririCode Specification 4.8.1
 * §8.4 (Runtime family). ARFA 1.3 P5: coded failures.
 *
 * @see https://github.com/KaririCode-PHP/exception/blob/main/README.md
 *
 * @api
 */
final class SandboxException extends RuntimeBase implements RuntimeException
{
    /** @var list<string> every service whose restore() failed, in registration order */
    public readonly array $serviceIds;

    /**
     * @param list<string> $serviceIds
     */
    private function __construct(array $serviceIds, string $message, Throwable $previous)
    {
        parent::__construct(errorCode: RtCode::SandboxRestoreFailed, message: $message, previous: $previous);
        $this->serviceIds = $serviceIds;
    }

    /**
     * @param list<string> $serviceIds every service whose restore() failed
     * @param Throwable $firstFailure kept as the previous exception
     */
    public static function restoreFailed(array $serviceIds, Throwable $firstFailure): self
    {
        $services = implode(', ', array_map(self::quote(...), $serviceIds));

        return new self(
            serviceIds: $serviceIds,
            message: "RequestSandbox could not restore {$services}; the first failure is the previous exception",
            previous: $firstFailure,
        );
    }
}
