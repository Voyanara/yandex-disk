<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Shared\Application;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Voyanara\YandexDisk\Shared\Application\ExponentialBackoff;
use Voyanara\YandexDisk\Shared\Application\NoRetry;

/**
 * Exponential backoff with full jitter: the pause before retry n is random in [0, min(max, base × 2^(n-1))].
 */
final class ExponentialBackoffTest extends TestCase
{
    public function test_defaults_allow_two_retries_with_growing_random_pauses(): void
    {
        $policy = $this->policy();

        $first = $policy->delay(1, null);
        $second = $policy->delay(2, null);

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertGreaterThanOrEqual(0.0, $first);
        self::assertLessThanOrEqual(0.5, $first);
        self::assertLessThanOrEqual(1.0, $second);
        self::assertNull($policy->delay(3, null), 'Three attempts in total: no third retry.');
    }

    public function test_pause_never_exceeds_the_ceiling(): void
    {
        $policy = new ExponentialBackoff(maxAttempts: 20, baseDelay: 1.0, maxDelay: 5.0, randomizer: $this->randomizer());

        for ($retry = 1; $retry < 20; ++$retry) {
            self::assertLessThanOrEqual(5.0, $policy->delay($retry, null));
        }
    }

    public function test_follows_retry_after_within_the_ceiling(): void
    {
        self::assertSame(12.0, $this->policy()->delay(1, 12));
    }

    public function test_retry_after_zero_still_gets_a_random_pause(): void
    {
        // Without jitter every client told "Retry-After: 0" would hit the API again in the same instant.
        $delay = $this->policy()->delay(1, 0);

        self::assertNotNull($delay);
        self::assertGreaterThan(0.0, $delay);
        self::assertLessThanOrEqual(0.5, $delay);
    }

    public function test_gives_up_when_retry_after_is_above_the_ceiling(): void
    {
        // Sleeping for minutes inside a web request or a queue worker is worse than failing with RateLimitExceeded.
        self::assertNull($this->policy()->delay(1, 31));
    }

    public function test_retry_after_does_not_add_attempts(): void
    {
        self::assertNull($this->policy()->delay(3, 1));
    }

    public function test_same_seed_gives_the_same_pauses(): void
    {
        self::assertSame($this->policy()->delay(2, null), $this->policy()->delay(2, null));
    }

    public function test_one_attempt_means_no_retries(): void
    {
        self::assertNull(new ExponentialBackoff(maxAttempts: 1)->delay(1, null));
    }

    public function test_works_without_an_explicit_randomizer(): void
    {
        $delay = new ExponentialBackoff()->delay(1, null);

        self::assertNotNull($delay);
        self::assertLessThanOrEqual(0.5, $delay);
    }

    /**
     * @return iterable<string, array{int, float, float}>
     */
    public static function invalid_settings(): iterable
    {
        yield 'no attempts' => [0, 0.5, 30.0];
        yield 'zero base delay' => [3, 0.0, 30.0];
        yield 'negative base delay' => [3, -1.0, 30.0];
        yield 'ceiling below the base' => [3, 2.0, 1.0];
        yield 'NAN base delay' => [3, \NAN, 30.0];
        yield 'NAN ceiling' => [3, 0.5, \NAN];
        yield 'infinite ceiling (a Retry-After of years would be honoured)' => [3, 0.5, \INF];
    }

    #[DataProvider('invalid_settings')]
    public function test_rejects_meaningless_settings(int $maxAttempts, float $baseDelay, float $maxDelay): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ExponentialBackoff($maxAttempts, $baseDelay, $maxDelay);
    }

    public function test_no_retry_never_retries(): void
    {
        self::assertNull(new NoRetry()->delay(1, null));
        self::assertNull(new NoRetry()->delay(1, 0));
    }

    private function policy(): ExponentialBackoff
    {
        return new ExponentialBackoff(randomizer: $this->randomizer());
    }

    private function randomizer(): Randomizer
    {
        return new Randomizer(new Xoshiro256StarStar(42));
    }
}
