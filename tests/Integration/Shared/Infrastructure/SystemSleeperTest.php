<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Shared\Infrastructure;

use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Shared\Infrastructure\SystemSleeper;

final class SystemSleeperTest extends TestCase
{
    public function test_sleeps_for_a_fraction_of_a_second(): void
    {
        $start = hrtime(true);

        new SystemSleeper()->sleep(0.02);

        self::assertGreaterThanOrEqual(19_000_000, hrtime(true) - $start);
    }

    public function test_ignores_zero_negative_and_non_finite_pauses(): void
    {
        $start = hrtime(true);

        new SystemSleeper()->sleep(0.0);
        new SystemSleeper()->sleep(-3.0);
        new SystemSleeper()->sleep(\NAN);

        // A loose bound: a loaded CI machine or Docker on Windows may stall for tens of milliseconds.
        self::assertLessThan(500_000_000, hrtime(true) - $start);
    }

    public function test_splits_long_pauses_so_they_are_not_truncated(): void
    {
        // usleep() takes an unsigned 32-bit number of microseconds: 2^32 µs + 0.1 s would sleep only 0.1 s.
        self::assertSame([4294, 967_396_000], SystemSleeper::split(4294.967396));
        self::assertSame([1, 500_000_000], SystemSleeper::split(1.5));
        self::assertSame([0, 999_999_999], SystemSleeper::split(0.9999999999));
    }
}
