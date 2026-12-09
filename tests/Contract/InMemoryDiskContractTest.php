<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Contract;

use Nyholm\Psr7\Factory\Psr17Factory;
use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Testing\InMemoryDisk;

final class InMemoryDiskContractTest extends DiskContract
{
    private InMemoryDisk $disk;

    protected function setUp(): void
    {
        $this->disk = new InMemoryDisk(new Psr17Factory());
        parent::setUp();
    }

    protected function resources(): Resources
    {
        return $this->disk;
    }

    protected function transfers(): Transfers
    {
        return $this->disk;
    }

    protected function base(): Path
    {
        return Path::fromString('app:/contract');
    }
}
