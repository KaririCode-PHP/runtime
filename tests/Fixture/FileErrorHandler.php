<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

use ErrorException;
use KaririCode\Contract\ErrorHandling\ErrorHandler;
use KaririCode\Contract\ErrorHandling\Incident;
use Throwable;
use WeakMap;

/**
 * A small process-level net for the built-in server test: install() turns
 * every PHP error that error_reporting() lets through into an
 * ErrorException, and report() appends one line per failure to a file,
 * under the request's X-Request-Id when it is safe.
 */
final class FileErrorHandler implements ErrorHandler
{
    private bool $installed = false;

    /** @var WeakMap<Throwable, Incident> */
    private WeakMap $incidents;

    public function __construct(private readonly string $file)
    {
        /** @var WeakMap<Throwable, Incident> $incidents */
        $incidents = new WeakMap();
        $this->incidents = $incidents;
    }

    #[\Override]
    public function install(): void
    {
        if ($this->installed) {
            return;
        }

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }

            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        $this->installed = true;
    }

    #[\Override]
    public function report(Throwable $error): Incident
    {
        $known = $this->incidents[$error] ?? null;

        if ($known !== null) {
            return $known;
        }

        $requested = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
        $incident = new ReportedFailure(is_string($requested) && preg_match('/\A[A-Za-z0-9._-]{1,128}\z/', $requested) === 1 ? $requested : bin2hex(random_bytes(16)));
        $this->incidents[$error] = $incident;
        file_put_contents($this->file, $incident->correlationId . ' ' . $error::class . ': ' . $error->getMessage() . "\n", FILE_APPEND | LOCK_EX);

        return $incident;
    }
}
