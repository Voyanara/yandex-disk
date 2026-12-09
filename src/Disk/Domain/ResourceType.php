<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

/**
 * Field "type" of a resource.
 */
enum ResourceType: string
{
    case Folder = 'dir';
    case File = 'file';
}
