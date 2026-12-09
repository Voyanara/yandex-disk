<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Laravel\MissingToken;
use Voyanara\YandexDisk\Laravel\Settings;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\YandexDiskFailed;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\YandexDisk;

/**
 * php artisan yandex-disk:status — checks the token of the package config (config/yandex-disk.php, the one the
 * YandexDisk client and facade use) and shows the space and limits of the Disk. Disks with a token or root of their
 * own are not checked. The token itself is never printed, not even in part.
 */
#[AsCommand(name: 'yandex-disk:status', description: 'Check the Yandex Disk token of config/yandex-disk.php and show the space and limits of the Disk')]
final class StatusCommand extends Command
{
    private const array UNITS = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];

    /** @var string */
    protected $signature = 'yandex-disk:status';

    /** @var string */
    protected $description = 'Check the Yandex Disk token of config/yandex-disk.php and show the space and limits of the Disk';

    public function handle(Repository $config): int
    {
        try {
            $settings = new Settings($config);
            $root = Path::fromString($settings->root());
            $info = $this->laravel->make(YandexDisk::class)->info();
        } catch (MissingToken|InvalidValue|InvalidArgumentException|YandexDiskFailed $e) {
            // Messages of the SDK never contain the token (AccessToken and the exceptions are built for that).
            $this->components->error($e->getMessage());
            if ($e instanceof ApiRequestFailed && $e->status === 403) {
                $this->components->warn('The token may lack the right cloud_api:disk.info: this command (and info()) needs it besides cloud_api:disk.app_folder.');
            }

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Client', 'package config (yandex-disk.*)');
        $this->components->twoColumnDetail('Token', 'valid (the Disk answered)');
        $this->components->twoColumnDetail('Mode', ($root->isAppFolder() ? 'application folder' : 'full Disk') . ' (' . $root->value . ')');
        $this->components->twoColumnDetail('Total space', $this->size($info->totalSpace));
        $this->components->twoColumnDetail('Used space', $this->size($info->usedSpace));
        $this->components->twoColumnDetail('Free space', $this->size($info->freeSpace()));
        $this->components->twoColumnDetail('Max file size', $this->size($info->maxFileSize));
        $this->components->twoColumnDetail('Trash size', $this->size($info->trashSize));

        return self::SUCCESS;
    }

    private function size(?int $bytes): string
    {
        if ($bytes === null) {
            return 'unknown';
        }

        $unit = 0;
        $value = (float) $bytes;
        while ($value >= 1024 && $unit < \count(self::UNITS) - 1) {
            $value /= 1024;
            ++$unit;
        }

        $human = $unit === 0 ? $bytes . ' B' : \sprintf('%.1f %s', $value, self::UNITS[$unit]);

        return \sprintf('%s (%d bytes)', $human, $bytes);
    }
}
