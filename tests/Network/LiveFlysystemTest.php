<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Network;

use League\Flysystem\FilesystemAdapter;
use Throwable;
use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Flysystem\YandexDiskAdapter;
use Voyanara\YandexDisk\Shared\Application\Sleeper;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\DefaultHttpClient;
use Voyanara\YandexDisk\Tests\Flysystem\FlysystemContract;
use Voyanara\YandexDisk\Tests\Support\TimingHttpClient;
use Voyanara\YandexDisk\YandexDisk;

/**
 * The Flysystem contract against the real Disk: composer test:network with YANDEX_DISK_TOKEN in the environment.
 * Everything happens in a fresh "app:/yandex-disk-sdk-flysystem-…" folder that is deleted for good afterwards.
 */
final class LiveFlysystemTest extends FlysystemContract
{
    private static ?YandexDisk $disk = null;
    private static ?string $root = null;

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
        try {
            if (self::$disk instanceof YandexDisk && self::$root !== null && self::$disk->resources()->exists(self::$root)) {
                self::$disk->resources()->delete(self::$root, permanently: true);
            }
        } catch (Throwable $e) {
            // Only the class of the failure and the folder: nothing here may carry the token.
            fwrite(STDERR, \sprintf("\nWarning: could not delete the test folder %s (%s); delete it by hand.\n", self::$root, $e::class));
        }

        self::$disk = null;
        self::$root = null;
    }

    protected static function createFilesystemAdapter(): FilesystemAdapter
    {
        // The pauses of the read-after-write wait after 202 are logged next to the requests.
        $sleeper = new class implements Sleeper {
            public function sleep(float $seconds): void
            {
                fwrite(\STDERR, \sprintf('  SLEEP %.2fs (adapter waits for an upload accepted with 202)
', $seconds));
                usleep((int) ($seconds * 1_000_000));
            }
        };

        return new YandexDiskAdapter(self::resources(), self::transfers(), self::root(), sleeper: $sleeper);
    }

    protected static function root(): string
    {
        return self::$root ??= 'app:/yandex-disk-sdk-flysystem-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
    }

    protected static function resources(): Resources
    {
        return self::disk()->resources();
    }

    protected static function transfers(): Transfers
    {
        return self::disk()->transfers();
    }

    private static function disk(): YandexDisk
    {
        if (self::$disk instanceof YandexDisk) {
            return self::$disk;
        }

        $token = getenv('YANDEX_DISK_TOKEN');
        if (!\is_string($token) || $token === '') {
            self::markTestSkipped('Set YANDEX_DISK_TOKEN to run the Flysystem contract against the real Disk.');
        }

        // TimingHttpClient logs every request with its duration to STDERR (no headers, no transfer link paths).
        self::$disk = YandexDisk::create($token, new TimingHttpClient(DefaultHttpClient::create()));
        self::$disk->resources()->createFolder(self::root(), recursive: true);

        return self::$disk;
    }
}
