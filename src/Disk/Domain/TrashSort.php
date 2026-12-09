<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

/**
 * Order of the Trash listing. The Trash accepts only these: "name" and "size" answer 400 (Polygon 08.12.2026).
 */
enum TrashSort: string
{
    case Deleted = 'deleted';
    case DeletedDescending = '-deleted';
    case Created = 'created';
    case CreatedDescending = '-created';
}
