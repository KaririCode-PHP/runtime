<?php

declare(strict_types=1);

namespace KaririCode\Runtime\Tests\Fixture;

final class FrankenPhpSimulator
{
    /** Requests the simulated server still has to deliver before stopping. */
    public static int $pendingRequests = 0;

    public static int $requestsDelivered = 0;

    public static function reset(int $pendingRequests): void
    {
        self::$pendingRequests = $pendingRequests;
        self::$requestsDelivered = 0;
    }
}
