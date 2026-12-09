<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Flysystem;

use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Testing\InMemoryDisk;

/**
 * The Flysystem adapter contract on InMemoryDisk (root "app:/").
 */
final class YandexDiskAdapterTest extends FlysystemContract
{
    private static ?InMemoryDisk $disk = null;

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();
        self::$disk = null;
    }

    protected static function root(): string
    {
        return 'app:/';
    }

    protected static function resources(): Resources
    {
        return self::$disk ??= new InMemoryDisk();
    }

    protected static function transfers(): Transfers
    {
        return self::$disk ??= new InMemoryDisk();
    }
}
