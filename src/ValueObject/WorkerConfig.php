<?php

declare(strict_types=1);

namespace KaririCode\Runtime\ValueObject;

use KaririCode\Runtime\Configuration\Environment;
use KaririCode\Runtime\Enum\DriverType;
use KaririCode\Runtime\Enum\RecycleReason;
use KaririCode\Runtime\Exception\ConfigurationException;
use KaririCode\Runtime\Exception\InvalidWorkerSettingException;

// ── WorkerConfig ─────────────────────────────────────────────────────
// Immutable worker settings. Each field states which driver honours it;
// a field is never advertised for a driver that ignores it.
//
//   driver         all          which runtime serves requests
//   workers        Swoole       FrankenPHP: Caddyfile `worker { num }`;
//                               RoadRunner: .rr.yaml `pool.num_workers`;
//                               FPM: `pm.max_children`
//   maxRequests    FrankenPHP,  requests per worker before recycling
//                  RoadRunner,  (Swoole: native `max_request`;
//                  Swoole       FPM: `pm.max_requests`); 0 = never
//   listen         Swoole       host:port or [ipv6]:port to bind
//   http2          Swoole       `open_http2_protocol`
//   memoryLimitMb  FrankenPHP,  recycle once real usage exceeds it;
//                  RoadRunner   0 = disabled
//
// Request timeouts are deliberately absent: they belong to the server
// (Caddy timeouts, RoadRunner `pool.supervisor.exec_ttl`, FPM
// `request_terminate_timeout`), which can interrupt a running request.
// ─────────────────────────────────────────────────────────────────────

/**
 * Says how a worker serves and when it is replaced: the driver; the requests
 * (FrankenPHP, RoadRunner and Swoole) and the memory (FrankenPHP and RoadRunner)
 * before recycling; and, for Swoole only, the worker count, the listen address and
 * HTTP/2.
 *
 * Preconditions: workers ≥ 1, maxRequests ≥ 0, memoryLimitMb ≥ 0 and a
 * valid listen address (RT_9410, RT_9411); fromEnvironment() reads the
 * KARIRICODE_* variables strictly.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none; fromEnvironment() reads the environment and
 * memory_limit.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Enum\DriverType;
 * use KaririCode\Runtime\Enum\RecycleReason;
 * use KaririCode\Runtime\ValueObject\WorkerConfig;
 *
 * $config = new WorkerConfig(DriverType::RoadRunner, maxRequests: 1000, memoryLimitMb: 256);
 *
 * assert($config->recycleReason(1000, 1_048_576) === RecycleReason::MaxRequests);
 * assert(WorkerConfig::defaultMemoryLimitMb('-1') === 0);   // no PHP limit, no recycling by memory
 * ```
 *
 * References: ADR-003; SPEC-001 §6, §10. ARFA 1.3 P1: immutable value.
 *
 * @api
 */
final readonly class WorkerConfig
{
    private const int BYTES_PER_MEGABYTE = 1_048_576;

    /** Recycle below PHP's own limit so the worker exits before a fatal. */
    private const int DEFAULT_MEMORY_SHARE_PERCENT = 80;

    /**
     * @throws ConfigurationException RT_9410 when a count is out of range, RT_9411 when the listen address is malformed
     */
    public function __construct(
        public DriverType $driver,
        public int $workers = 4,
        public int $maxRequests = 500,
        public string $listen = '0.0.0.0:8000',
        public bool $http2 = true,
        public int $memoryLimitMb = 0,
    ) {
        if ($workers < 1) {
            throw InvalidWorkerSettingException::belowOne(setting: 'workers', value: $workers);
        }

        if ($maxRequests < 0) {
            throw InvalidWorkerSettingException::negative(setting: 'maxRequests', value: $maxRequests);
        }

        if ($memoryLimitMb < 0) {
            throw InvalidWorkerSettingException::negative(setting: 'memoryLimitMb', value: $memoryLimitMb);
        }

        ListenAddress::fromString($listen);
    }

    /**
     * Reads KARIRICODE_* variables. When KARIRICODE_MEMORY_LIMIT_MB is
     * unset, the threshold defaults to 80% of PHP's memory_limit (0 when
     * memory_limit is -1), so the recycle is reachable under any ini.
     *
     * @throws ConfigurationException RT_9400 to RT_9402, RT_9410 or RT_9411
     */
    public static function fromEnvironment(Environment $environment = new Environment()): self
    {
        return new self(
            driver: DriverType::fromEnvironment($environment),
            workers: $environment->integer('KARIRICODE_WORKERS', 4),
            maxRequests: $environment->integer('KARIRICODE_MAX_REQUESTS', 500),
            listen: $environment->get('KARIRICODE_LISTEN') ?? '0.0.0.0:8000',
            http2: $environment->boolean('KARIRICODE_HTTP2', true),
            memoryLimitMb: $environment->integer(
                'KARIRICODE_MEMORY_LIMIT_MB',
                self::defaultMemoryLimitMb((string) ini_get('memory_limit')),
            ),
        );
    }

    /**
     * @param string $phpMemoryLimit an ini shorthand such as "128M", "1G" or "-1"
     */
    public static function defaultMemoryLimitMb(string $phpMemoryLimit): int
    {
        if ($phpMemoryLimit === '') {
            return 0;
        }

        $bytes = ini_parse_quantity($phpMemoryLimit);

        if ($bytes <= 0) {
            return 0;
        }

        return intdiv($bytes * self::DEFAULT_MEMORY_SHARE_PERCENT, 100 * self::BYTES_PER_MEGABYTE);
    }

    /**
     * Pure recycling decision, evaluated after each response is sent.
     * Memory wins over the request count because it signals a leak.
     */
    public function recycleReason(int $requestsServed, int $memoryUsageBytes): ?RecycleReason
    {
        if ($this->memoryLimitMb > 0 && $memoryUsageBytes > $this->memoryLimitMb * self::BYTES_PER_MEGABYTE) {
            return RecycleReason::MemoryLimit;
        }

        if ($this->maxRequests > 0 && $requestsServed >= $this->maxRequests) {
            return RecycleReason::MaxRequests;
        }

        return null;
    }
}
