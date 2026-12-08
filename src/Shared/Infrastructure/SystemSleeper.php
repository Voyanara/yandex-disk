<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure;

use Voyanara\YandexDisk\Shared\Application\Sleeper;

/**
 * Sleeps with time_nanosleep(): usleep() takes an unsigned 32-bit number of microseconds and silently truncates
 * pauses longer than about 71 minutes. Zero, negative and non-finite pauses are skipped.
 *
 * @internal
 */
final readonly class SystemSleeper implements Sleeper
{
    public function sleep(float $seconds): void
    {
        if (!is_finite($seconds) || $seconds <= 0.0) {
            return;
        }

        [$whole, $nanoseconds] = self::split($seconds);
        time_nanosleep($whole, $nanoseconds);
    }

    /**
     * @return array{int, int} whole seconds and the remaining nanoseconds (0…999 999 999)
     */
    public static function split(float $seconds): array
    {
        $whole = (int) floor($seconds);

        return [$whole, min(999_999_999, (int) round(($seconds - $whole) * 1_000_000_000))];
    }
}
