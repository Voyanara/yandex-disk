<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

/**
 * The file type the Disk detected on upload (field "media_type"). Values the documentation does not list read as
 * {@see MediaType::Unknown}, so a new type on the server does not break the SDK.
 *
 * @see https://yandex.ru/dev/disk-api/doc/ru/reference/all-files
 */
enum MediaType: string
{
    case Audio = 'audio';
    case Backup = 'backup';
    case Book = 'book';
    case Compressed = 'compressed';
    case Data = 'data';
    case Development = 'development';
    case DiskImage = 'diskimage';
    case Document = 'document';
    case Encoded = 'encoded';
    case Executable = 'executable';
    case Flash = 'flash';
    case Font = 'font';
    case Image = 'image';
    case Settings = 'settings';
    case Spreadsheet = 'spreadsheet';
    case Text = 'text';
    case Unknown = 'unknown';
    case Video = 'video';
    case Web = 'web';

    public static function fromApi(string $value): self
    {
        return self::tryFrom($value) ?? self::Unknown;
    }
}
