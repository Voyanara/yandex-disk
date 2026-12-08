<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Disk\Domain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\TrashPath;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Trash paths: "trash:/<name>_<hash>" as returned by the Trash listing
 * (Polygon run 08.12.2026: trash:/dir-moved_372145299eaff98e52be8d24d9b869a12a59a210).
 */
final class TrashPathTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function normalised(): iterable
    {
        yield 'as returned by the API' => [
            'trash:/dir-moved_372145299eaff98e52be8d24d9b869a12a59a210',
            'trash:/dir-moved_372145299eaff98e52be8d24d9b869a12a59a210',
        ];
        yield 'without scheme' => ['/cat.png', 'trash:/cat.png'];
        yield 'nested' => ['trash:/folder_1408546879/file.txt', 'trash:/folder_1408546879/file.txt'];
        yield 'root' => ['trash:/', 'trash:/'];
        yield 'root without slash' => ['trash:', 'trash:/'];
        yield 'trailing slash' => ['trash:/folder_1/', 'trash:/folder_1'];
        yield 'upper-case scheme' => ['TRASH:/a', 'trash:/a'];
    }

    #[DataProvider('normalised')]
    public function test_normalises_the_path(string $input, string $expected): void
    {
        self::assertSame($expected, TrashPath::fromString($input)->value);
    }

    public function test_name_may_exceed_255_characters_because_the_api_appends_a_suffix(): void
    {
        $name = str_repeat('a', 255) . '_372145299eaff98e52be8d24d9b869a12a59a210';

        self::assertSame('trash:/' . $name, TrashPath::fromString('trash:/' . $name)->value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        yield 'empty' => [''];
        yield 'Disk path' => ['disk:/a'];
        yield 'app folder path' => ['app:/a'];
        yield 'relative' => ['a'];
        yield 'scheme without slash before a name' => ['trash:foo'];
        yield 'empty segment' => ['trash:/a//b'];
        yield 'parent directory' => ['trash:/a/..'];
        yield 'control character' => ["trash:/a\tb"];
        yield 'longer than 32760 characters' => ['trash:/' . str_repeat('a/', 16380) . 'a'];
    }

    #[DataProvider('invalid')]
    public function test_rejects_an_invalid_path(string $path): void
    {
        $this->expectException(InvalidValue::class);

        TrashPath::fromString($path);
    }

    public function test_survives_serialization(): void
    {
        $path = TrashPath::fromString('trash:/a_1');
        $restored = unserialize(serialize($path));

        self::assertInstanceOf(TrashPath::class, $restored);
        self::assertSame('trash:/a_1', $restored->value);
    }

    public function test_cannot_be_forged_through_unserialize(): void
    {
        $class = TrashPath::class;
        $value = 'disk:/a';
        $forged = \sprintf('O:%d:"%s":1:{s:5:"value";s:%d:"%s";}', \strlen($class), $class, \strlen($value), $value);

        $this->expectException(InvalidValue::class);

        unserialize($forged);
    }

    public function test_knows_the_root(): void
    {
        self::assertTrue(TrashPath::fromString('trash:/')->isRoot());
        self::assertFalse(TrashPath::fromString('trash:/a')->isRoot());
    }
}
