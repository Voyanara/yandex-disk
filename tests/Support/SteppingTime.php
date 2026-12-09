<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Support;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Voyanara\YandexDisk\Shared\Application\Sleeper;

/**
 * A clock that moves only when something sleeps: waiting loops run instantly and see the time they waited.
 */
final class SteppingTime implements ClockInterface, Sleeper
{
    /** @var list<float> */
    public array $pauses = [];

    public function __construct(private float $now = 1_796_774_400.0) {}

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(\sprintf('@%.6F', $this->now));
    }

    public function sleep(float $seconds): void
    {
        $this->pauses[] = $seconds;
        $this->now += $seconds;
    }
}
