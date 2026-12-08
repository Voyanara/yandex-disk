<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application;

use InvalidArgumentException;
use Random\IntervalBoundary;
use Random\Randomizer;

/**
 * Exponential backoff with full jitter: before repetition n the SDK waits a random time in
 * (0, min(maxDelay, baseDelay × 2^(n-1))]. Retry-After of the server is honoured as a minimum when it fits under the
 * ceiling; a longer
 * Retry-After means giving up at once (the caller gets RateLimitExceeded with retryAfter instead of a worker asleep
 * for an hour).
 */
final readonly class ExponentialBackoff implements RetryPolicy
{
    private Randomizer $randomizer;

    /**
     * @param int             $maxAttempts attempts in total, the first one included (1 means no repetitions)
     * @param float           $baseDelay   seconds, the ceiling of the first pause
     * @param float           $maxDelay    seconds, the ceiling of any pause and the longest Retry-After honoured
     * @param Randomizer|null $randomizer  for reproducible pauses in tests
     *
     * @throws InvalidArgumentException for fewer than one attempt, a non-positive base or a ceiling below the base
     */
    public function __construct(
        private int $maxAttempts = 3,
        private float $baseDelay = 0.5,
        private float $maxDelay = 30.0,
        ?Randomizer $randomizer = null,
    ) {
        if ($maxAttempts < 1 || !is_finite($baseDelay) || !is_finite($maxDelay) || $baseDelay <= 0.0 || $maxDelay < $baseDelay) {
            throw new InvalidArgumentException('Expected at least one attempt, a positive finite base delay and a finite ceiling not below it.');
        }

        $this->randomizer = $randomizer ?? new Randomizer();
    }

    public function delay(int $retry, ?int $retryAfter): ?float
    {
        if ($retry >= $this->maxAttempts) {
            return null;
        }

        if ($retryAfter !== null && $retryAfter > $this->maxDelay) {
            return null;
        }

        $ceiling = min($this->maxDelay, $this->baseDelay * 2 ** ($retry - 1));
        $jitter = $this->randomizer->getFloat(0.0, $ceiling, IntervalBoundary::OpenClosed);

        // Retry-After is a minimum; the jitter keeps clients told "0" from coming back in the same instant.
        return $retryAfter === null ? $jitter : max((float) $retryAfter, $jitter);
    }
}
