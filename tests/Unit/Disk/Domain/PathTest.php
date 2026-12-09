<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Disk\Domain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Path formats: docs-official/spec/00-general.md §3 (disk:/, app:/, limits 255 and 32760 characters).
 * Dot segments are not resolved by the API (Polygon run 08.12.2026, answer 20), so they are rejected here.
 */
final class PathTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function normalised(): iterable
    {
        yield 'absolute without scheme' => ['/foo/bar.txt', 'disk:/foo/bar.txt'];
        yield 'with disk scheme' => ['disk:/foo/bar.txt', 'disk:/foo/bar.txt'];
        yield 'relative' => ['foo/bar.txt', 'disk:/foo/bar.txt'];
        yield 'app folder' => ['app:/backups/db.sql.gz', 'app:/backups/db.sql.gz'];
        yield 'trailing slash removed' => ['/foo/bar/', 'disk:/foo/bar'];
        yield 'app folder trailing slash' => ['app:/backups/', 'app:/backups'];
        yield 'root' => ['/', 'disk:/'];
        yield 'disk root' => ['disk:/', 'disk:/'];
        yield 'disk scheme without slash' => ['disk:', 'disk:/'];
        yield 'app root' => ['app:/', 'app:/'];
        yield 'app scheme without slash' => ['app:', 'app:/'];
        yield 'upper-case app scheme' => ['APP:/db.sql', 'app:/db.sql'];
        yield 'mixed-case disk scheme' => ['Disk:/a', 'disk:/a'];
    }

    #[DataProvider('normalised')]
    public function test_normalises_the_path(string $input, string $expected): void
    {
        self::assertSame($expected, Path::fromString($input)->value);
    }

    /**
     * Names that are legal on the Disk; several come from the Flysystem adapter test case (special paths).
     *
     * @return iterable<string, array{string}>
     */
    public static function unusual_but_valid_names(): iterable
    {
        yield 'three dots' => ['/...'];
        yield 'dots inside a name' => ['/a..b/c.d.e'];
        yield 'spaces' => ['/my folder/my file.txt'];
        yield 'cyrillic' => ['/Документы/отчёт.pdf'];
        yield 'query-like characters' => ['/a&permanently=true#x?y.txt'];
        yield 'braces' => ['/some{0}/file{name}.txt'];
        yield 'colon inside' => ['/a:b.txt'];
        yield 'percent' => ['/100%.txt'];
        yield 'emoji' => ['/😀.txt'];
    }

    #[DataProvider('unusual_but_valid_names')]
    public function test_accepts_unusual_but_valid_names(string $path): void
    {
        self::assertSame('disk:' . $path, Path::fromString($path)->value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        yield 'empty' => [''];
        yield 'empty segment' => ['/a//b'];
        yield 'current directory' => ['/./a'];
        yield 'parent directory' => ['/a/../b'];
        yield 'parent at the end' => ['/a/..'];
        yield 'escape from app folder' => ['app:/..'];
        yield 'line feed' => ["/a\nb"];
        yield 'NUL' => ["/a\0b"];
        yield 'DEL' => ["/a\x7Fb"];
        yield 'Trash path' => ['trash:/a'];
        yield 'Trash path in another case' => ['Trash:/a'];
        yield 'shared disk path' => ['vd:abc123:disk:/a'];
        yield 'shared disk path in upper case' => ['VD:abc123:disk:/a'];
        yield 'scheme without slash before a name' => ['disk:foo'];
        yield 'app scheme without slash before a name' => ['app:foo'];
        yield 'invalid UTF-8' => ["/\xFF\xFE"];
        yield 'C1 control character' => ["/a\u{85}b"];
    }

    #[DataProvider('invalid')]
    public function test_rejects_an_invalid_path(string $path): void
    {
        $this->expectException(InvalidValue::class);

        Path::fromString($path);
    }

    public function test_name_may_have_255_characters(): void
    {
        $name = str_repeat('я', 255);

        self::assertSame('disk:/' . $name, Path::fromString('/' . $name)->value);
    }

    public function test_rejects_a_name_longer_than_255_characters(): void
    {
        $this->expectException(InvalidValue::class);
        $this->expectExceptionMessage('longer than 255 characters');

        Path::fromString('/' . str_repeat('я', 256));
    }

    public function test_huge_input_is_refused_before_it_is_split(): void
    {
        $before = memory_get_peak_usage();

        try {
            Path::fromString('/' . str_repeat('a/', 2_000_000) . 'a');
            self::fail('Expected InvalidValue');
        } catch (InvalidValue $e) {
            self::assertStringContainsString('longer than 32760 characters', $e->getMessage());
        }

        self::assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function test_error_message_shows_the_path_as_given(): void
    {
        $this->expectExceptionMessage('"disk:/a/./b"');

        Path::fromString('disk:/a/./b');
    }

    public function test_survives_serialization(): void
    {
        $path = Path::fromString('app:/a/b');

        $restored = unserialize(serialize($path));

        self::assertInstanceOf(Path::class, $restored);
        self::assertTrue($path->equals($restored));
    }

    public function test_cannot_be_forged_through_unserialize(): void
    {
        $class = Path::class;
        $value = 'disk:/../../x';
        $forged = \sprintf('O:%d:"%s":1:{s:5:"value";s:%d:"%s";}', \strlen($class), $class, \strlen($value), $value);

        $this->expectException(InvalidValue::class);

        unserialize($forged);
    }

    public function test_path_may_have_32760_characters(): void
    {
        $path = $this->pathOfLength(32760);

        self::assertSame('disk:' . $path, Path::fromString($path)->value);
    }

    public function test_rejects_a_path_longer_than_32760_characters(): void
    {
        $this->expectException(InvalidValue::class);
        $this->expectExceptionMessage('longer than 32760 characters');

        Path::fromString($this->pathOfLength(32761));
    }

    public function test_knows_the_root(): void
    {
        self::assertTrue(Path::fromString('/')->isRoot());
        self::assertTrue(Path::fromString('app:/')->isRoot());
        self::assertFalse(Path::fromString('/a')->isRoot());
    }

    public function test_knows_the_app_folder(): void
    {
        self::assertTrue(Path::fromString('app:/a')->isAppFolder());
        self::assertFalse(Path::fromString('/a')->isAppFolder());
    }

    public function test_compares_by_value(): void
    {
        self::assertTrue(Path::fromString('/a/b')->equals(Path::fromString('disk:/a/b/')));
        self::assertFalse(Path::fromString('/a/b')->equals(Path::fromString('app:/a/b')));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function parents(): iterable
    {
        yield 'nested file' => ['/a/b/c.txt', 'disk:/a/b'];
        yield 'top level' => ['/a', 'disk:/'];
        yield 'app folder' => ['app:/x/y', 'app:/x'];
        yield 'app top level' => ['app:/x', 'app:/'];
        yield 'disk root' => ['/', null];
        yield 'app root' => ['app:/', null];
    }

    #[DataProvider('parents')]
    public function test_knows_its_parent(string $path, ?string $parent): void
    {
        self::assertSame($parent, Path::fromString($path)->parent()?->value);
    }

    public function test_knows_its_name(): void
    {
        self::assertSame('c.txt', Path::fromString('/a/b/c.txt')->name());
        self::assertSame('Отчёт 2026', Path::fromString('app:/Отчёт 2026')->name());
        self::assertSame('', Path::fromString('/')->name());
    }

    public function test_gives_the_path_without_the_scheme(): void
    {
        self::assertSame('/a/b.txt', Path::fromString('disk:/a/b.txt')->relative());
        self::assertSame('/a', Path::fromString('app:/a')->relative());
        self::assertSame('/', Path::fromString('/')->relative());
    }

    public function test_builds_a_child_path(): void
    {
        self::assertSame('disk:/a/b/c.txt', Path::fromString('/a')->child('b/c.txt')->value);
        self::assertSame('app:/c.txt', Path::fromString('app:/')->child('/c.txt/')->value);
        self::assertSame('disk:/a', Path::fromString('/a')->child('')->value);
    }

    public function test_a_child_path_follows_the_same_rules(): void
    {
        $this->expectException(InvalidValue::class);

        Path::fromString('/a')->child('../etc');
    }

    public function test_tells_whether_it_lies_inside_another_path(): void
    {
        $root = Path::fromString('/backups');

        self::assertTrue(Path::fromString('/backups/db.sql')->isInside($root));
        self::assertTrue(Path::fromString('/backups/a/b')->isInside($root));
        self::assertFalse(Path::fromString('/backups')->isInside($root));
        self::assertFalse(Path::fromString('/backups-old/db.sql')->isInside($root));
        self::assertFalse(Path::fromString('app:/backups/db.sql')->isInside($root));
        self::assertTrue(Path::fromString('/a')->isInside(Path::fromString('/')));
        self::assertFalse(Path::fromString('/')->isInside(Path::fromString('/')));
    }

    /**
     * "/aaa…/aaa…" made of 255-character names, without the scheme, exactly $length characters long.
     */
    private function pathOfLength(int $length): string
    {
        $path = '';
        while (mb_strlen($path) + 256 <= $length) {
            $path .= '/' . str_repeat('a', 255);
        }

        $rest = $length - mb_strlen($path);

        return $rest > 1 ? $path . '/' . str_repeat('я', $rest - 1) : $path . str_repeat('a', $rest);
    }
}
