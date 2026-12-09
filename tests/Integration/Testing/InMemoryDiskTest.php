<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Testing;

use DateTimeImmutable;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Voyanara\YandexDisk\Disk\Domain\DiskResource;
use Voyanara\YandexDisk\Disk\Domain\MediaType;
use Voyanara\YandexDisk\Disk\Domain\ResourceSort;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiError;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Testing\InMemoryDisk;
use Voyanara\YandexDisk\Tests\Support\FrozenClock;

/**
 * What InMemoryDisk does beyond the shared contract (tests/Contract): the less common branches.
 */
final class InMemoryDiskTest extends TestCase
{
    private InMemoryDisk $disk;

    protected function setUp(): void
    {
        $this->disk = new InMemoryDisk(new Psr17Factory(), new FrozenClock(new DateTimeImmutable('2026-12-09T10:00:00+00:00')));
    }

    public function test_finds_a_stream_factory_itself(): void
    {
        $disk = new InMemoryDisk();
        $disk->upload('/a.txt', Stream::create('x'));

        self::assertSame('x', (string) $disk->download('/a.txt'));
    }

    public function test_uses_the_clock(): void
    {
        $this->disk->upload('/a.txt', Stream::create('x'));

        self::assertSame('2026-12-09T10:00:00+00:00', $this->disk->get('/a.txt')->modified->format(\DATE_ATOM));
    }

    public function test_roots_exist_and_are_folders(): void
    {
        self::assertTrue($this->disk->exists('/'));
        self::assertTrue($this->disk->exists('app:/'));
        self::assertTrue($this->disk->get('/')->isFolder());
        self::assertSame([], [...$this->disk->list('app:/')]);
    }

    public function test_lists_a_missing_folder_as_not_found(): void
    {
        $this->expectException(NotFound::class);

        [...$this->disk->list('/missing')];
    }

    public function test_sorts_by_size_descending_keeping_folders_first(): void
    {
        $this->disk->createFolder('/dir-a');
        $this->disk->createFolder('/dir-b');
        $this->disk->upload('/small.txt', Stream::create('1'));
        $this->disk->upload('/big.txt', Stream::create('12345'));

        $names = array_map(static fn(DiskResource $item): string => $item->name, [...$this->disk->list('/', ResourceSort::SizeDescending)]);

        self::assertSame(['dir-b', 'dir-a', 'big.txt', 'small.txt'], $names);
    }

    /**
     * @return iterable<string, array{ResourceSort}>
     */
    public static function sorts(): iterable
    {
        yield 'path' => [ResourceSort::Path];
        yield 'created' => [ResourceSort::Created];
        yield 'modified' => [ResourceSort::Modified];
    }

    #[DataProvider('sorts')]
    public function test_sorts_by_other_fields(ResourceSort $sort): void
    {
        $this->disk->upload('/b.txt', Stream::create('b'));
        $this->disk->upload('/a.txt', Stream::create('a'));

        self::assertCount(2, [...$this->disk->list('/', $sort)]);
    }

    public function test_refuses_a_bad_page_size(): void
    {
        $this->expectException(InvalidValue::class);

        $this->disk->list('/', pageSize: 0);
    }

    public function test_guesses_mime_types_from_the_extension(): void
    {
        $this->disk->upload('/a.svg', Stream::create('<svg/>'));
        $this->disk->upload('/noext', Stream::create('x'));
        $this->disk->createFolder('/dir');

        self::assertSame('image/svg+xml', $this->disk->get('/a.svg')->mimeType);
        self::assertSame('application/octet-stream', $this->disk->get('/noext')->mimeType);
        self::assertNull($this->disk->get('/dir')->mimeType);
    }

    public function test_an_upload_onto_a_folder_is_a_conflict_even_with_overwrite(): void
    {
        $this->disk->createFolder('/dir');

        try {
            $this->disk->upload('/dir', Stream::create('x'), overwrite: true);
            self::fail('Expected Conflict');
        } catch (Conflict $e) {
            self::assertSame('DiskPathPointsToExistentDirectoryError', $e->error);
        }
    }

    public function test_a_file_in_the_way_stops_folder_creation(): void
    {
        $this->disk->upload('/a', Stream::create('x'));

        try {
            $this->disk->createFolder('/a', recursive: true);
            self::fail('Expected Conflict');
        } catch (Conflict $e) {
            self::assertSame('DiskResourceAlreadyExistsError', $e->error);
        }
    }

    public function test_creating_a_root_is_a_conflict_and_recursively_nothing(): void
    {
        $this->disk->createFolder('/', recursive: true);

        $this->expectException(Conflict::class);

        $this->disk->createFolder('/');
    }

    public function test_keeps_the_creation_time_when_overwriting(): void
    {
        $this->disk->upload('/a.txt', Stream::create('1'));
        $created = $this->disk->get('/a.txt')->created;

        $this->disk->upload('/a.txt', Stream::create('22'), overwrite: true);

        self::assertEquals($created, $this->disk->get('/a.txt')->created);
        self::assertSame(2, $this->disk->get('/a.txt')->size);
    }

    public function test_uploads_from_a_resource(): void
    {
        $file = fopen('php://temp', 'w+b');
        self::assertIsResource($file);
        fwrite($file, 'from a resource');
        rewind($file);

        $this->disk->upload('/a.txt', $file);

        self::assertSame('from a resource', (string) $this->disk->download('/a.txt'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function not_streams(): iterable
    {
        yield 'string' => ['content'];
        yield 'null' => [null];
    }

    #[DataProvider('not_streams')]
    public function test_refuses_contents_that_are_not_a_stream(mixed $contents): void
    {
        $this->expectException(InvalidValue::class);

        // @phpstan-ignore argument.type (deliberately wrong)
        $this->disk->upload('/a.txt', $contents);
    }

    public function test_refuses_a_write_only_resource(): void
    {
        $name = (string) tempnam(sys_get_temp_dir(), 'yandex-disk-test-');
        $file = fopen($name, 'wb');

        try {
            $this->expectException(InvalidValue::class);

            self::assertIsResource($file);
            $this->disk->upload('/a.txt', $file);
        } finally {
            @unlink($name);
        }
    }

    public function test_refuses_to_delete_a_root(): void
    {
        $this->expectException(InvalidValue::class);

        $this->disk->delete('app:/', permanently: true);
    }

    public function test_deletes_only_the_file_with_the_given_md5(): void
    {
        $this->disk->upload('/a.txt', Stream::create('abc'));

        try {
            $this->disk->delete('/a.txt', md5: str_repeat('0', 32));
            self::fail('Expected Conflict');
        } catch (Conflict) {
            self::assertTrue($this->disk->exists('/a.txt'));
        }

        $this->disk->delete('/a.txt', md5: strtoupper(md5('abc')));
        self::assertFalse($this->disk->exists('/a.txt'));
    }

    public function test_md5_is_only_for_files(): void
    {
        $this->disk->createFolder('/dir');

        $this->expectException(ApiError::class);

        $this->disk->delete('/dir', md5: md5('x'));
    }

    public function test_refuses_a_malformed_md5(): void
    {
        $this->expectException(InvalidValue::class);

        $this->disk->delete('/a.txt', md5: 'abc');
    }

    public function test_cannot_copy_a_folder_into_itself(): void
    {
        $this->disk->createFolder('/dir');

        $this->expectException(ApiError::class);

        $this->disk->copy('/dir', '/dir/inner');
    }

    public function test_copying_a_missing_resource_is_not_found(): void
    {
        $this->expectException(NotFound::class);

        $this->disk->move('/missing', '/b');
    }

    public function test_cannot_download_a_folder(): void
    {
        $this->disk->createFolder('/dir');

        $this->expectException(LogicException::class);

        $this->disk->download('/dir');
    }

    public function test_downloads_into_a_local_file(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'yandex-disk-test-');
        $this->disk->upload('/a.txt', Stream::create('saved'));

        try {
            self::assertSame(5, $this->disk->downloadTo('/a.txt', $file));
            self::assertSame('saved', file_get_contents($file));
        } finally {
            @unlink($file);
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function bad_targets(): iterable
    {
        yield 'empty name' => [''];
        yield 'NUL byte' => ["a\0b"];
        yield 'number' => [5];
    }

    #[DataProvider('bad_targets')]
    public function test_refuses_a_bad_target(mixed $target): void
    {
        $this->disk->upload('/a.txt', Stream::create('x'));

        $this->expectException(InvalidValue::class);

        // @phpstan-ignore argument.type (deliberately wrong)
        $this->disk->downloadTo('/a.txt', $target);
    }

    public function test_reports_a_target_that_cannot_be_written(): void
    {
        $name = (string) tempnam(sys_get_temp_dir(), 'yandex-disk-test-');
        $target = fopen($name, 'rb');
        @unlink($name);
        $this->disk->upload('/a.txt', Stream::create('x'));

        $this->expectException(RuntimeException::class);

        self::assertIsResource($target);
        $this->disk->downloadTo('/a.txt', $target);
    }

    public function test_checks_the_source_link_like_the_real_disk(): void
    {
        $this->expectException(InvalidValue::class);

        $this->disk->uploadFromUrl('/a.png', 'ftp://example.com/a.png');
    }

    public function test_does_not_download_from_the_internet(): void
    {
        $this->expectException(LogicException::class);

        $this->disk->uploadFromUrl('/a.png', 'https://example.com/a.png');
    }

    public function test_copies_and_moves_custom_properties_and_forgets_them_on_delete(): void
    {
        $this->disk->createFolder('/d');
        $this->disk->upload('/d/a.txt', Stream::create('x'));
        $this->disk->setCustomProperties('/d/a.txt', ['tag' => 'x', 'n' => 2, 'ok' => true, 'ratio' => 1.5]);

        $this->disk->copy('/d', '/copy');
        $this->disk->move('/d', '/moved');

        self::assertSame(['tag' => 'x', 'n' => 2, 'ok' => true, 'ratio' => 1.5], $this->disk->get('/copy/a.txt')->customProperties);
        self::assertSame(['tag' => 'x', 'n' => 2, 'ok' => true, 'ratio' => 1.5], $this->disk->get('/moved/a.txt')->customProperties);

        $this->disk->delete('/moved/a.txt');
        $this->disk->upload('/moved/a.txt', Stream::create('y'));
        self::assertSame([], $this->disk->get('/moved/a.txt')->customProperties);
    }

    public function test_properties_of_a_folder_can_be_set(): void
    {
        $this->disk->createFolder('/d');

        self::assertSame(['a' => '1'], $this->disk->setCustomProperties('/d', ['a' => '1'])->customProperties);
    }

    public function test_filters_files_by_media_type_and_sorts_them_by_name(): void
    {
        $this->disk->createFolder('/d');
        $this->disk->upload('/d/b.png', Stream::create('x'));
        $this->disk->upload('/a.png', Stream::create('x'));
        $this->disk->upload('/c.txt', Stream::create('x'));
        $this->disk->upload('/noext', Stream::create('x'));

        $images = array_map(static fn(DiskResource $file): string => $file->path->value, [...$this->disk->files([MediaType::Image])]);

        self::assertSame(['disk:/a.png', 'disk:/d/b.png'], $images);
        self::assertSame(MediaType::Executable, $this->disk->get('/noext')->mediaType);
        self::assertCount(4, [...$this->disk->files()]);
    }

    public function test_last_uploaded_keeps_the_order_after_moving_and_filters_by_type(): void
    {
        $this->disk->upload('/a.png', Stream::create('x'));
        $this->disk->upload('/b.txt', Stream::create('x'));
        $this->disk->upload('/c.png', Stream::create('x'));
        $this->disk->move('/a.png', '/renamed.png');
        $this->disk->copy('/b.txt', '/copied.txt');

        $names = static fn(DiskResource ...$files): array => array_map(static fn(DiskResource $file): string => $file->name, $files);

        self::assertSame(['c.png', 'b.txt', 'renamed.png'], $names(...$this->disk->lastUploaded()));
        self::assertSame(['c.png', 'renamed.png'], $names(...$this->disk->lastUploaded(5, [MediaType::Image])));
        self::assertSame(['c.png'], $names(...$this->disk->lastUploaded(1)));
    }

    /**
     * @return iterable<string, array{\Closure(InMemoryDisk): mixed}>
     */
    public static function invalid_new_calls(): iterable
    {
        yield 'no properties' => [static fn(InMemoryDisk $d): DiskResource => $d->setCustomProperties('/a.txt', [])];
        yield 'unknown media type' => [static fn(InMemoryDisk $d): iterable => $d->files([MediaType::Unknown])];
        yield 'page size 0' => [static fn(InMemoryDisk $d): iterable => $d->files([], 0)];
        yield 'limit 0' => [static fn(InMemoryDisk $d): array => $d->lastUploaded(0)];
    }

    /**
     * @param \Closure(InMemoryDisk): mixed $call
     */
    #[DataProvider('invalid_new_calls')]
    public function test_refuses_invalid_arguments_of_the_new_calls(\Closure $call): void
    {
        $this->disk->upload('/a.txt', Stream::create('x'));

        $this->expectException(InvalidValue::class);

        $call($this->disk);
    }
}
