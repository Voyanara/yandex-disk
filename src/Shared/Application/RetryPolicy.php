<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application;

/**
 * How long to wait before repeating a request, and when to give up.
 *
 * Which answers may be repeated at all is decided by the SDK per operation (reading requests on 429, 5xx and network
 * errors; changing requests only on 429). The policy only counts attempts and picks the pause.
 * Built in: {@see ExponentialBackoff} (default) and {@see NoRetry}.
 */
interface RetryPolicy
{
    /**
     * @param int      $retry      number of the repetition about to happen: 1 for the first one
     * @param int|null $retryAfter seconds asked by the server in Retry-After, null when it asked nothing
     *
     * @return float|null seconds to wait before the repetition, or null to give up and return the last answer
     */
    public function delay(int $retry, ?int $retryAfter): ?float;
}
