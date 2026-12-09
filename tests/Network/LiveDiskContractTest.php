<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Network;

use Nyholm\Psr7\Stream;
use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Publication\Domain\PublicRight;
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

    public function test_saves_a_file_from_the_internet(): void
    {
        $this->disk()->transfers()->uploadFromUrl(self::at('robots.txt'), 'https://yandex.ru/robots.txt');

        $file = $this->disk()->resources()->get(self::at('robots.txt'));
        self::assertTrue($file->isFile());
        self::assertGreaterThan(0, $file->size);
    }

    /**
     * Only reading: on a personal account the API refuses changeSettings() in any form (400 with accesses, 404 with a
     * lifetime; a test run against the live API, 09.12.2026). It is documented for Yandex 360 organisations.
     */
    public function test_reads_access_settings_of_a_published_file(): void
    {
        $this->disk()->transfers()->upload(self::at('shared.txt'), Stream::create('shared'));
        $this->disk()->publications()->publish(self::at('shared.txt'));

        $settings = $this->disk()->publications()->settings(self::at('shared.txt'));
        $available = $this->disk()->publications()->availableSettings(self::at('shared.txt'));

        self::assertFalse($settings->hasPassword);
        self::assertTrue($available->allows(PublicRight::Read));

        $this->disk()->publications()->unpublish(self::at('shared.txt'));
    }

    public function test_saves_a_published_file_to_the_disk(): void
    {
        $this->disk()->transfers()->upload(self::at('original.txt'), Stream::create('to be saved'));
        $published = $this->disk()->publications()->publish(self::at('original.txt'));

        $this->disk()->publicResources()->saveToDisk($published->publicKey, name: 'saved.txt', folder: self::at(''));

        self::assertSame('to be saved', (string) $this->disk()->transfers()->download(self::at('saved.txt')));
        $this->disk()->publications()->unpublish(self::at('original.txt'));
    }

    private function disk(): YandexDisk
    {
        return self::$disk ?? throw new \LogicException('setUp() creates the client.');
    }
}
