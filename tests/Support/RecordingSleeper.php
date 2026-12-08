<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Support;

use Voyanara\YandexDisk\Shared\Application\Sleeper;

final class RecordingSleeper implements Sleeper
{
    /** @var list<float> */
    public array $pauses = [];

    public function sleep(float $seconds): void
    {
        $this->pauses[] = $seconds;
    }
}
