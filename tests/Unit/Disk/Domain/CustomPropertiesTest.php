<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Disk\Domain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\CustomProperties;
use Voyanara\YandexDisk\Disk\Domain\MediaType;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Rules from https://yandex.ru/dev/disk-api/doc/ru/reference/meta-add: flat name–value pairs, null removes a key,
 * at most 1024 characters for the JSON object.
 */
final class CustomPropertiesTest extends TestCase
{
    public function test_keeps_scalars_and_nulls(): void
    {
        $properties = CustomProperties::fromArray(['a' => 'x', 'b' => 1, 'c' => 1.5, 'd' => false, 'e' => null]);

        self::assertSame(['a' => 'x', 'b' => 1, 'c' => 1.5, 'd' => false, 'e' => null], $properties->values);
    }

    public function test_keeps_names_made_of_digits(): void
    {
        // PHP turns the key "2024" into an integer; the API name is still "2024".
        $properties = CustomProperties::fromArray(['2024' => 'x', 0 => 'y']);

        self::assertSame([2024 => 'x', 0 => 'y'], $properties->values);
        self::assertSame([7 => 'a', 2024 => 'x', 0 => 'y'], $properties->applyTo([7 => 'a']));
    }

    public function test_applies_changes_and_removals(): void
    {
        $change = CustomProperties::fromArray(['bar' => '2', 'oof' => null, 'foo' => '1']);

        self::assertSame(['bar' => '2', 'foo' => '1'], $change->applyTo(['oof' => '3', 'bar' => '0']));
    }

    public function test_accepts_exactly_1024_characters(): void
    {
        $value = str_repeat('ж', CustomProperties::MAX_LENGTH - \strlen('{"a":""}'));

        self::assertSame($value, CustomProperties::fromArray(['a' => $value])->values['a']);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function invalid(): iterable
    {
        yield 'nothing' => [[]];
        yield 'empty name' => [['' => 'a']];
        yield 'invalid UTF-8 value' => [['a' => "\xC3\x28"]];
        yield 'invalid UTF-8 name' => [["\xC3\x28" => 'a']];
        yield 'array value' => [['a' => []]];
        yield 'object value' => [['a' => new \stdClass()]];
        yield 'infinite number' => [['a' => \INF]];
        yield 'not a number' => [['a' => \NAN]];
        yield '1025 characters' => [['a' => str_repeat('x', CustomProperties::MAX_LENGTH - \strlen('{"a":""}') + 1)]];
    }

    /**
     * @param array<array-key, mixed> $values
     */
    #[DataProvider('invalid')]
    public function test_refuses(array $values): void
    {
        $this->expectException(InvalidValue::class);

        CustomProperties::fromArray($values);
    }

    public function test_a_media_type_filter_drops_repeats(): void
    {
        self::assertSame(['image', 'video'], MediaType::filter([MediaType::Image, MediaType::Video, MediaType::Image]));
        self::assertSame([], MediaType::filter([]));
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function invalid_filters(): iterable
    {
        yield 'unknown' => [[MediaType::Unknown]];
        yield 'a string' => [['image']];
    }

    /**
     * @param array<array-key, mixed> $types
     */
    #[DataProvider('invalid_filters')]
    public function test_refuses_a_media_type_filter(array $types): void
    {
        $this->expectException(InvalidValue::class);

        MediaType::filter($types);
    }
}
