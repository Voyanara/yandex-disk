<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Laravel;

use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;
use League\Flysystem\FilesystemOperator;
use RuntimeException;
use Voyanara\YandexDisk\YandexDisk;

/**
 * The "yandex-disk" Storage disk. Everything Flysystem offers works as on other disks; for the rest of the API
 * (publishing, the Trash, Disk info) take the SDK client of this very disk with client().
 *
 * url() is not supported: files on Yandex Disk have no public address unless published (client()->publications()).
 * temporaryUrl() works once the application defines it, e.g. a signed route that streams the file:
 *
 *     Storage::disk('yandex')->buildTemporaryUrlsUsing(
 *         fn (string $path, DateTimeInterface $expiration) => URL::temporarySignedRoute('yandex.download', $expiration, ['path' => $path]),
 *     );
 */
final class YandexDiskFilesystemAdapter extends FilesystemAdapter
{
    /**
     * @param array<array-key, mixed> $config
     */
    public function __construct(FilesystemOperator $driver, FlysystemAdapter $adapter, array $config, private readonly YandexDisk $client)
    {
        parent::__construct($driver, $adapter, $config);
    }

    /**
     * The SDK client this disk works through: the package singleton, or a client with the token of the disk.
     */
    public function client(): YandexDisk
    {
        return $this->client;
    }

    /**
     * @param string $path
     *
     * @throws RuntimeException always: Yandex Disk files have no permanent public URL
     */
    public function url($path): never
    {
        throw new RuntimeException(
            'Yandex Disk files have no public URL. Publish the file to get a public link'
            . ' with $disk->client()->publications()->publish($disk->path($path)), or define temporary URLs with'
            . ' buildTemporaryUrlsUsing() and use temporaryUrl().',
        );
    }
}
