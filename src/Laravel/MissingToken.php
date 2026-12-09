<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Laravel;

use LogicException;

/**
 * The client or the disk is used, but no token is configured.
 */
final class MissingToken extends LogicException
{
    public static function inConfig(): self
    {
        return new self(
            'Yandex Disk token is not set: put YANDEX_DISK_TOKEN=<OAuth token> into .env (config key yandex-disk.token)'
            . ' or give the disk its own "token".',
        );
    }
}
