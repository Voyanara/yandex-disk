<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * A change of custom properties of a resource: names to new values, null removes a property. A name made of digits
 * becomes an integer key in PHP ("2024" => 2024); it is still sent as the name "2024".
 *
 * The API takes only flat name–value pairs and at most 1024 characters for the whole JSON object
 * (https://yandex.ru/dev/disk-api/doc/ru/reference/meta-add).
 */
final readonly class CustomProperties
{
    public const int MAX_LENGTH = 1024;

    /**
     * @param array<array-key, string|int|float|bool|null> $values
     */
    private function __construct(public array $values) {}

    /**
     * @param array<array-key, mixed> $values
     *
     * @throws InvalidValue for no values, an empty name, text that is not UTF-8, a value that is not a scalar or null,
     *                      or more than 1024 characters of JSON
     */
    public static function fromArray(array $values): self
    {
        if ($values === []) {
            throw new InvalidValue('Invalid custom properties: nothing to set.');
        }

        $checked = [];
        foreach ($values as $name => $value) {
            if ($name === '' || (\is_string($name) && !mb_check_encoding($name, 'UTF-8'))) {
                throw new InvalidValue('Invalid custom properties: every name must be non-empty UTF-8 text.');
            }

            if (\is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                throw new InvalidValue(\sprintf('Invalid custom property "%s": the value is not UTF-8 text.', $name));
            }

            if ($value !== null && !\is_scalar($value)) {
                throw new InvalidValue(\sprintf('Invalid custom property "%s": expected a string, a number, a boolean or null.', $name));
            }

            if (\is_float($value) && !is_finite($value)) {
                throw new InvalidValue(\sprintf('Invalid custom property "%s": a number must be finite.', $name));
            }

            $checked[$name] = $value;
        }

        $length = mb_strlen(json_encode((object) $checked, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION));
        if ($length > self::MAX_LENGTH) {
            throw new InvalidValue(\sprintf('Invalid custom properties: %d characters of JSON, at most %d.', $length, self::MAX_LENGTH));
        }

        return new self($checked);
    }

    /**
     * The properties after this change is applied to $current: values replaced, nulls removed.
     *
     * @param array<array-key, scalar|null> $current
     *
     * @return array<array-key, scalar|null>
     */
    public function applyTo(array $current): array
    {
        foreach ($this->values as $name => $value) {
            if ($value === null) {
                unset($current[$name]);
            } else {
                $current[$name] = $value;
            }
        }

        return $current;
    }
}
