<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Exception;

use KaririCode\Exception\ContainerException;

// ── Exception: ContainerEntryException ───────────────────────────────
// A container entry of another type (code 9420).
// ─────────────────────────────────────────────────────────────────────

/**
 * A container entry that resolved to something other than an instance of
 * the class it is named after.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-010): a kariricode/contract ContainerFailure failure, code RT_9420
 * (RtCode::UnexpectedContainerEntry). Its private constructor fixes the
 * code; each named constructor states one rule.
 *
 * Preconditions: built only by its named constructors; a message states
 * the rule and never repeats a value a client supplied (E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Exception\ContainerEntryException;
 * use KaririCode\Runtime\Provider\RuntimeFactory;
 * use Psr\Container\ContainerInterface;
 * use Psr\Log\LoggerInterface;
 *
 * $container = new class implements ContainerInterface {
 *     public function get(string $id): mixed
 *     {
 *         return 'not a logger';
 *     }
 *
 *     public function has(string $id): bool
 *     {
 *         return $id === LoggerInterface::class;
 *     }
 * };
 *
 * try {
 *     (new RuntimeFactory())($container);
 * } catch (ContainerEntryException $refused) {
 *     assert($refused->id === LoggerInterface::class && $refused->type === 'string');
 * }
 * assert(isset($refused));
 * ```
 *
 * References: ADR-004; KaririCode Specification 4.8.1 §8.4; ADR-008,
 * ADR-010.
 *
 * @see https://github.com/KaririCode-PHP/exception
 *
 * @api
 */
final class ContainerEntryException extends ContainerException implements RuntimeException
{
    /** The container entry, a class name. */
    public private(set) string $id = '';

    /** What it resolved to, as get_debug_type() names it. */
    public private(set) string $type = '';

    private function __construct(string $message)
    {
        parent::__construct(errorCode: RtCode::UnexpectedContainerEntry, message: $message);
    }

    public static function unexpectedType(string $id, string $type): self
    {
        $failure = new self('Container entry ' . self::quote($id) . ' resolved to ' . $type . ', not an instance of that class.');
        $failure->id = $id;
        $failure->type = $type;

        return $failure;
    }
}
