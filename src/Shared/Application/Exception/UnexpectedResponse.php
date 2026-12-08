<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

/**
 * The API answered with a success status, but the answer cannot be used: broken JSON, a missing required field,
 * an unknown value of an enumeration or a status the SDK does not expect.
 */
final class UnexpectedResponse extends YandexDiskFailed
{
    public static function invalidJson(string $operation): self
    {
        return new self(\sprintf('Yandex Disk API: the answer to %s is not valid JSON.', MessageText::clean($operation, 100)));
    }

    public static function missingField(string $operation, string $field): self
    {
        return new self(\sprintf(
            'Yandex Disk API: the answer to %s has no "%s" field.',
            MessageText::clean($operation, 100),
            MessageText::clean($field, 100),
        ));
    }

    public static function unexpectedStatus(string $operation, int $status): self
    {
        return new self(\sprintf('Yandex Disk API: unexpected HTTP %d for %s.', $status, MessageText::clean($operation, 100)));
    }

    public static function unknownValue(string $operation, string $field, string $value): self
    {
        return new self(\sprintf(
            'Yandex Disk API: unknown value "%s" of "%s" in the answer to %s.',
            MessageText::clean($value, 100),
            MessageText::clean($field, 100),
            MessageText::clean($operation, 100),
        ));
    }
}
