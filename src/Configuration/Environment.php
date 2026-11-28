<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Configuration;

use KaririCode\Runtime\Exception\ConfigurationException;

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
// Tests (and embedders) can pass an explicit variable map; the process
// environment is then ignored entirely.
// ─────────────────────────────────────────────────────────────────────

final readonly class Environment
{
    /**
     * @param array<string, string>|null $variables explicit source; null reads the process environment
     */
    public function __construct(
        private ?array $variables = null,
    ) {}

    public function get(string $name): ?string
    {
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

        return filter_var(trim($value), FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
            ?? throw ConfigurationException::invalidEnvironmentValue($name, $value, 'an integer');
    }

    public function boolean(string $name, bool $default): bool
    {
        $value = $this->get($name);

        if ($value === null || trim($value) === '') {
            return $default;
        }

        return filter_var(trim($value), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            ?? throw ConfigurationException::invalidEnvironmentValue(
                $name,
                $value,
                'a boolean (true/false, 1/0, on/off, yes/no)',
            );
    }
}
