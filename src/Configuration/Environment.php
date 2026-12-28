<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Configuration;

use KaririCode\Contract\Environment\EnvironmentResolver;
use KaririCode\Runtime\Exception\InvalidEnvironmentValueException;

// ── Environment ──────────────────────────────────────────────────────
// Single source of truth for environment lookups used by the runtime.
//
// Resolution order: $_ENV → $_SERVER → getenv(). $_ENV is often empty
// under the production php.ini (variables_order = "GPCS"), CLI and
// worker SAPIs expose variables through $_SERVER, and getenv() covers
// values injected by the process manager.
//
// Parsing is strict: a variable that is set but malformed raises
// RT_9402 instead of silently degrading to a default. Misconfiguration
// surfaces at boot, not as surprising behaviour in production.
//
// Tests (and embedders) can pass an explicit variable map, and an
// application the EnvironmentResolver it already configures its other
// packages with; the process environment is then ignored entirely.
// ─────────────────────────────────────────────────────────────────────

/**
 * Reads the runtime's settings from the process environment, from an
 * explicit map or from the application's EnvironmentResolver, and parses
 * them strictly.
 *
 * Preconditions: names are the KARIRICODE_* variables and the markers the
 * process managers set (FRANKENPHP_WORKER, RR_MODE); a value that is set
 * but malformed fails with RT_9402 instead of falling back to the default.
 * Detection asks an EnvironmentResolver for the markers: one that does not
 * see the process needs KARIRICODE_RUNTIME_DRIVER. The drivers themselves
 * always check their marker in the process.
 *
 * Thread-safety: immutable; reads the superglobals and getenv() on each
 * call and caches nothing.
 *
 * Side effects: none; it never writes the environment.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Runtime\Configuration\Environment;
 *
 * $environment = new Environment(['KARIRICODE_MAX_REQUESTS' => '1000', 'KARIRICODE_HTTP2' => 'off']);
 *
 * assert($environment->integer('KARIRICODE_MAX_REQUESTS', 500) === 1000);
 * assert($environment->boolean('KARIRICODE_HTTP2', true) === false);
 * assert($environment->integer('KARIRICODE_WORKERS', 4) === 4);   // not set
 * ```
 *
 * References: SPEC-001 §6; kariricode/contract Environment\EnvironmentResolver; Spec V4.3.3 §8.3 (fail closed). ARFA 1.3 P1:
 * configuration as an immutable value.
 *
 * @see https://www.php.net/manual/en/ini.core.php#ini.variables-order
 *
 * @api
 */
final readonly class Environment
{
    /**
     * @param array<string, string>|EnvironmentResolver|null $variables explicit source; null reads the process environment
     */
    public function __construct(
        private array|EnvironmentResolver|null $variables = null,
    ) {}

    public function get(string $name): ?string
    {
        if ($this->variables instanceof EnvironmentResolver) {
            return $this->variables->get($name);
        }

        if ($this->variables !== null) {
            return $this->variables[$name] ?? null;
        }

        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? $value : null;
    }

    /**
     * PHP truthiness of a marker variable: set, non-empty and not "0".
     *
     * Mirrors how Symfony Runtime reads FRANKENPHP_WORKER, so a marker
     * set by a process manager is recognised whatever its exact value.
     */
    public function isEnabled(string $name): bool
    {
        $value = $this->get($name);

        return $value !== null && $value !== '' && $value !== '0';
    }

    public function integer(string $name, int $default): int
    {
        $value = $this->get($name);

        if ($value === null || trim($value) === '') {
            return $default;
        }

        return filter_var(value: trim($value), filter: FILTER_VALIDATE_INT, options: FILTER_NULL_ON_FAILURE)
            ?? throw InvalidEnvironmentValueException::notAnInteger(name: $name, value: $value);
    }

    public function boolean(string $name, bool $default): bool
    {
        $value = $this->get($name);

        if ($value === null || trim($value) === '') {
            return $default;
        }

        return filter_var(value: trim($value), filter: FILTER_VALIDATE_BOOLEAN, options: FILTER_NULL_ON_FAILURE)
            ?? throw InvalidEnvironmentValueException::notABoolean(name: $name, value: $value);
    }
}
