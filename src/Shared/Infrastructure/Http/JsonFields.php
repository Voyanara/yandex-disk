<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure\Http;

use DateTimeImmutable;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;

/**
 * Readers for fields of API answers. Required fields that are missing or of the wrong type make the answer
 * unexpected; optional fields with an unusual value read as null, so a change on the server does not break the SDK.
 *
 * @internal
 */
final class JsonFields
{
    /**
     * @param array<array-key, mixed> $data
     *
     * @throws UnexpectedResponse
     */
    public static function text(#[\SensitiveParameter] array $data, string $field, string $operation): string
    {
        if (!\array_key_exists($field, $data)) {
            throw UnexpectedResponse::missingField($operation, $field);
        }

        $value = $data[$field];
        if (!\is_string($value) || $value === '') {
            throw UnexpectedResponse::unknownValue($operation, $field, \is_scalar($value) ? (string) $value : get_debug_type($value));
        }

        return $value;
    }

    /**
     * ISO 8601 with an offset ("2026-12-08T22:48:12+00:00"), with or without fractions of a second.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws UnexpectedResponse
     */
    public static function time(#[\SensitiveParameter] array $data, string $field, string $operation): DateTimeImmutable
    {
        $value = self::text($data, $field, $operation);

        return self::parseTime($value) ?? throw UnexpectedResponse::unknownValue($operation, $field, $value);
    }

    public static function optionalTime(mixed $value): ?DateTimeImmutable
    {
        return \is_string($value) ? self::parseTime($value) : null;
    }

    /**
     * @throws UnexpectedResponse for a negative size
     */
    public static function size(mixed $value, string $operation): ?int
    {
        if (!\is_int($value)) {
            return null;
        }

        return $value >= 0 ? $value : throw UnexpectedResponse::unknownValue($operation, 'size', (string) $value);
    }

    public static function optionalText(mixed $value): ?string
    {
        return \is_string($value) && $value !== '' ? $value : null;
    }

    public static function optionalInt(mixed $value): ?int
    {
        return \is_int($value) ? $value : null;
    }

    /**
     * Flat name-value pairs only, as the API documents custom_properties.
     *
     * @return array<string, scalar|null>
     */
    public static function properties(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }

        $properties = [];
        foreach ($value as $name => $property) {
            if (\is_string($name) && ($property === null || \is_scalar($property))) {
                $properties[$name] = $property;
            }
        }

        return $properties;
    }

    private static function parseTime(string $value): ?DateTimeImmutable
    {
        // PHP keeps microseconds: up to 9 fractional digits (nanoseconds) are cut to 6.
        $value = (string) preg_replace('/(\.\d{6})\d{1,3}(?=[+\-Z])/', '$1', $value);
        foreach (['!Y-m-d\TH:i:sP', '!Y-m-d\TH:i:s.uP'] as $format) {
            $time = DateTimeImmutable::createFromFormat($format, $value);
            if ($time !== false && DateTimeImmutable::getLastErrors() === false) {
                return $time;
            }
        }

        return null;
    }
}
