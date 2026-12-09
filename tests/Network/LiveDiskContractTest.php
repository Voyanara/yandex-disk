<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Network;

use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\DefaultHttpClient;
use Voyanara\YandexDisk\Tests\Contract\DiskContract;
use Voyanara\YandexDisk\Tests\Support\TimingHttpClient;
use Voyanara\YandexDisk\YandexDisk;

/**
 * The contract against the real Disk: composer test:network with YANDEX_DISK_TOKEN in the environment.
 * Everything happens in a fresh "app:/yandex-disk-sdk-contract-…" folder that is deleted for good afterwards.
 * The token needs the rights cloud_api:disk.app_folder (or disk.read and disk.write).
 */
final class LiveDiskContractTest extends DiskContract
{
    private static ?YandexDisk $disk = null;

    protected function setUp(): void
    {
        $token = getenv('YANDEX_DISK_TOKEN');
        if (!\is_string($token) || $token === '') {
            self::markTestSkipped('Set YANDEX_DISK_TOKEN to run the contract against the real Disk.');
        }

        // TimingHttpClient logs every request with its duration to STDERR (no headers, no transfer link paths).
        self::$disk ??= YandexDisk::create($token, new TimingHttpClient(DefaultHttpClient::create()));
        parent::setUp();
    }

    protected function resources(): Resources
    {
        return $this->disk()->resources();
    }

    protected function transfers(): Transfers
    {
        return $this->disk()->transfers();
    }

    protected function base(): Path
    {
        return Path::fromString('app:/yandex-disk-sdk-contract-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)));
    }

    private function disk(): YandexDisk
    {
        return self::$disk ?? throw new \LogicException('setUp() creates the client.');
    }
}
