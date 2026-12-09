<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Domain;

/**
 * A level of access to a published resource, from the highest. Values the documentation does not list read as
 * {@see PublicRight::Unknown}.
 *
 * @see https://yandex.ru/dev/disk-api/doc/ru/reference/public-settings-change
 */
enum PublicRight: string
{
    case Write = 'write';
    case Read = 'read';
    case ReadWithoutDownload = 'read_without_download';
    case ReadWithPassword = 'read_with_password';
    case ReadWithPasswordWithoutDownload = 'read_with_password_without_download';
    case Unknown = 'unknown';

    public static function fromApi(string $value): self
    {
        return self::tryFrom($value) ?? self::Unknown;
    }

    public function needsPassword(): bool
    {
        return $this === self::ReadWithPassword || $this === self::ReadWithPasswordWithoutDownload;
    }
}
