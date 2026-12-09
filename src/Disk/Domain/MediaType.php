<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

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

    /**
     * Checks a filter of media types (files, last-uploaded) and gives its values without repeats.
     *
     * @param array<array-key, mixed> $types
     *
     * @return list<string>
     *
     * @throws InvalidValue for something that is not a MediaType, or Unknown (the API cannot filter by it)
     */
    public static function filter(array $types): array
    {
        $values = [];
        foreach ($types as $type) {
            if (!$type instanceof self || $type === self::Unknown) {
                throw new InvalidValue('Invalid media type filter: expected MediaType cases other than Unknown.');
            }

            $values[$type->value] = $type->value;
        }

        return array_values($values);
    }
}
