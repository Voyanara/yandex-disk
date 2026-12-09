<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use Voyanara\YandexDisk\Disk\Application\Operations;
use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Disk\Application\Trash;
use Voyanara\YandexDisk\Disk\Domain\DiskInfo;
use Voyanara\YandexDisk\Publication\Application\Publications;
use Voyanara\YandexDisk\Publication\Application\PublicResources;
use Voyanara\YandexDisk\Shared\Domain\AccessToken;

/**
 * The YandexDisk client of the container, configured by config/yandex-disk.php.
 *
 *     YandexDisk::info()->freeSpace();
 *     YandexDisk::transfers()->upload('app:/reports/2026.pdf', fopen($file, 'rb'));
 *
 * In tests, put a client on a fake PSR-18 client into the container (or bind "yandex-disk.http_client").
 *
 * @method static DiskInfo                         info()                                       space and limits of the Disk
 * @method static Resources                        resources()                                  files and folders
 * @method static Transfers                        transfers()                                  streamed uploads and downloads
 * @method static Trash                            trash()                                      the Trash
 * @method static Operations                       operations()                                 asynchronous operations
 * @method static Publications                     publications()                               public links to your resources
 * @method static PublicResources                  publicResources()                            resources published by anyone
 * @method static \Voyanara\YandexDisk\YandexDisk withToken(string|AccessToken $token)       the same settings for another account
 *
 * @see \Voyanara\YandexDisk\YandexDisk
 */
final class YandexDisk extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Voyanara\YandexDisk\YandexDisk::class;
    }
}
