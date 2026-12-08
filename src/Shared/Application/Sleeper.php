<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application;

/**
 * Pauses between repetitions and status checks of operations. Replaceable in tests and in event loops.
 */
interface Sleeper
{
    public function sleep(float $seconds): void;
}
