<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

/**
 * Order of a folder listing. Whatever the order, the API returns all folders first and then all files.
 */
enum ResourceSort: string
{
    case Name = 'name';
    case NameDescending = '-name';
    case Path = 'path';
    case PathDescending = '-path';
    case Created = 'created';
    case CreatedDescending = '-created';
    case Modified = 'modified';
    case ModifiedDescending = '-modified';
    case Size = 'size';
    case SizeDescending = '-size';
}
