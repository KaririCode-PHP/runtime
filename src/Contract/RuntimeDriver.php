<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Contract;

use KaririCode\Runtime\ValueObject\RuntimeResult;
use KaririCode\Runtime\ValueObject\WorkerConfig;
use Psr\Http\Server\RequestHandlerInterface;

// ── RuntimeDriver ────────────────────────────────────────────────────
// Transport adapter between a worker runtime and a PSR-15 handler.
//
// A driver owns only transport: how a request arrives and how the
// response leaves. The request bracket (sandbox, events, accounting,
// generic 500) is shared through Lifecycle\RequestCycle, and process
// termination belongs to Runtime::run().
//
// Contract:
//   isAvailable()  static, side-effect free; true only when every
//                  requirement (SAPI marker, extension, packages) holds
//   configure()    called exactly once, before serve()
//   serve()        runs the transport loop and RETURNS when the worker
//                  must stop (recycle or server shutdown); it never
//                  exits the process itself (ADR-005). Implementations
//                  declared `never` remain compatible (never ⊂ void).
//   metrics()      snapshot for this worker process
// ─────────────────────────────────────────────────────────────────────

/**
 * The transport port of the runtime: a driver turns what its server hands
 * the worker into PSR-7 requests for a PSR-15 handler and writes the
 * responses back, nothing more.
 *
 * Preconditions: isAvailable() is checked before construction; configure()
 * runs once, before serve(); serve() returns when the worker must stop and
 * never exits the process (ADR-005).
 *
 * Thread-safety: one driver per worker process; a driver serves one request
 * at a time (ADR-006).
 *
 * Side effects: serve() reads from and writes to the server's transport and
 * emits the lifecycle events through RequestCycle.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Contract\RuntimeDriver;
 * use KaririCode\Runtime\Enum\DriverType;
 * use KaririCode\Runtime\Runtime;
 * use KaririCode\Runtime\ValueObject\RuntimeResult;
 * use KaririCode\Runtime\ValueObject\WorkerConfig;
 * use Psr\Http\Server\RequestHandlerInterface;
 *
 * $driver = new class implements RuntimeDriver {
 *     public int $workers = 0;
 *
 *     public static function isAvailable(): bool
 *     {
 *         return true;
 *     }
 *
 *     public function configure(WorkerConfig $config): void
 *     {
 *         $this->workers = $config->workers;
 *     }
 *
 *     public function serve(RequestHandlerInterface $handler): void {}
 *
 *     public function metrics(): RuntimeResult
 *     {
 *         return new RuntimeResult(DriverType::PhpFpm, 0, 0, 0.0, 0, 0.0);
 *     }
 * };
 * Runtime::boot(
 *     new WorkerConfig(DriverType::PhpFpm, workers: 2),
 *     driverFactory: static fn(): RuntimeDriver => $driver,
 * );
 *
 * assert($driver->workers === 2);
 * ```
 *
 * References: ADR-001, ADR-005; SPEC-001 §3, §4; Spec V4.3.3 §5. ARFA 1.3
 * P4: transport behind one port.
 *
 * @see https://www.php-fig.org/psr/psr-15/
 *
 * @api
 */
interface RuntimeDriver
{
    public static function isAvailable(): bool;

    public function configure(WorkerConfig $config): void;

    public function serve(RequestHandlerInterface $handler): void;

    public function metrics(): RuntimeResult;
}
