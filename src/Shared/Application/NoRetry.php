<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application;

/**
 * Every request is sent once: for queue workers that retry jobs themselves, and for tests.
 */
final readonly class NoRetry implements RetryPolicy
{
    public function delay(int $retry, ?int $retryAfter): ?float
    {
        return null;
    }
}
