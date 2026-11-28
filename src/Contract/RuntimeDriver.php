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

interface RuntimeDriver
{
    public static function isAvailable(): bool;

    public function configure(WorkerConfig $config): void;

    public function serve(RequestHandlerInterface $handler): void;

    public function metrics(): RuntimeResult;
}
