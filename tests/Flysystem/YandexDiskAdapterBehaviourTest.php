<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Flysystem;

use Closure;
use DateTimeImmutable;
use League\Flysystem\ChecksumAlgoIsNotSupported;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToCheckDirectoryExistence;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToProvideChecksum;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Voyanara\YandexDisk\Disk\Domain\DiskResource;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Flysystem\YandexDiskAdapter;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiError;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Tests\Support\ChunkOnlyStream;
use Voyanara\YandexDisk\Tests\Support\RecordingSleeper;

/**
 * What the Flysystem contract does not check: the behaviour of the real Disk that InMemoryDisk lacks (202 uploads,
 * the Trash), options of the adapter, memory use and the mapping of SDK failures to Flysystem exceptions.
 */
final class YandexDiskAdapterBehaviourTest extends TestCase
{
    private ScriptedDisk $disk;
    private RecordingSleeper $sleeper;

    protected function setUp(): void
    {
        $this->disk = new ScriptedDisk();
        $this->sleeper = new RecordingSleeper();
    }

    // Writing

    public function test_writes_with_overwrite(): void
    {
        $this->adapter()->write('a.txt', 'contents', new Config());

        self::assertSame(['upload app:/a.txt overwrite'], $this->disk->calls);
        self::assertSame('contents', (string) $this->disk->memory->download('app:/a.txt'));
    }

    public function test_creates_missing_parents_after_a_conflict_and_writes_again(): void
    {
        $this->adapter()->write('a/b/c.txt', 'contents', new Config());

        self::assertSame(['upload app:/a/b/c.txt overwrite', 'createFolder app:/a/b recursive', 'upload app:/a/b/c.txt overwrite'], $this->disk->calls);
        self::assertSame('contents', (string) $this->disk->memory->download('app:/a/b/c.txt'));
    }

    public function test_sends_a_stream_again_from_where_it_was_after_creating_parents(): void
    {
        $stream = $this->resource('skip:contents');
        fseek($stream, 5);

        $this->adapter()->writeStream('a/b.txt', $stream, new Config());

        self::assertSame('contents', (string) $this->disk->memory->download('app:/a/b.txt'));
    }

    public function test_cannot_send_a_consumed_pipe_again(): void
    {
        $pipe = $this->pipe('contents');

        try {
            $this->adapter()->writeStream('a/b.txt', $pipe, new Config());
            self::fail('Expected UnableToWriteFile');
        } catch (UnableToWriteFile $e) {
            self::assertStringContainsString('cannot be rewound', $e->getMessage());
            self::assertFalse($this->disk->memory->exists('app:/a/b.txt'));
        }
    }

    public function test_sends_a_pipe_again_when_the_failed_upload_did_not_read_it(): void
    {
        $pipe = $this->pipe('contents');
        $this->disk->failures['upload'] = [$this->conflict('DiskPathDoesntExistsError')];

        $this->adapter()->writeStream('a/b.txt', $pipe, new Config());

        self::assertSame('contents', (string) $this->disk->memory->download('app:/a/b.txt'));
    }

    public function test_creates_parents_only_once(): void
    {
        $this->disk->failures['upload'] = [$this->conflict('DiskPathDoesntExistsError'), $second = $this->conflict('DiskPathDoesntExistsError')];

        $e = $this->failure(fn() => $this->adapter()->write('a/b.txt', 'x', new Config()), UnableToWriteFile::class);

        self::assertSame($second, $e->getPrevious());
        self::assertSame(['upload app:/a/b.txt overwrite', 'createFolder app:/a recursive', 'upload app:/a/b.txt overwrite'], $this->disk->calls);
    }

    public function test_other_conflicts_do_not_create_parents(): void
    {
        $this->disk->memory->createFolder('app:/a.txt');

        $e = $this->failure(fn() => $this->adapter()->write('a.txt', 'x', new Config()), UnableToWriteFile::class);

        self::assertInstanceOf(Conflict::class, $e->getPrevious());
        self::assertSame(['upload app:/a.txt overwrite'], $this->disk->calls);
    }

    public function test_writing_never_publishes(): void
    {
        $this->adapter()->write('a.txt', 'x', new Config([Config::OPTION_VISIBILITY => 'public', Config::OPTION_DIRECTORY_VISIBILITY => 'public']));

        self::assertSame(['upload app:/a.txt overwrite'], $this->disk->calls);
    }

    public function test_waits_for_an_accepted_upload_to_appear(): void
    {
        $this->disk->acceptUploads = true;
        $this->disk->hiddenFor = 3;

        $this->adapter()->write('a.txt', 'x', new Config());

        self::assertSame([0.5, 0.5, 0.5], $this->sleeper->pauses);
        self::assertSame(['upload app:/a.txt overwrite', 'get app:/a.txt', 'get app:/a.txt', 'get app:/a.txt', 'get app:/a.txt'], $this->disk->calls);
    }

    public function test_does_not_wait_for_a_stored_upload(): void
    {
        $this->disk->hiddenFor = 3;

        $this->adapter()->write('a.txt', 'x', new Config());

        self::assertSame([], $this->sleeper->pauses);
    }

    public function test_waits_for_an_accepted_upload_at_most_ten_seconds(): void
    {
        $this->disk->acceptUploads = true;
        $this->disk->hiddenFor = 1000;

        $this->adapter()->writeStream('a.txt', $this->resource('x'), new Config());

        self::assertEqualsWithDelta(10.0, array_sum($this->sleeper->pauses), 0.001);
        self::assertCount(21, array_filter($this->disk->calls, static fn(string $call): bool => $call === 'get app:/a.txt'));
    }

    public function test_a_failure_while_waiting_ends_the_wait_without_failing_the_write(): void
    {
        $this->disk->acceptUploads = true;
        $this->disk->failures['get'] = [new ApiError(500, 'InternalServerError', null, null, [], 'GET /v1/disk/resources')];

        $this->adapter()->write('a.txt', 'x', new Config());

        self::assertSame([], $this->sleeper->pauses);
    }

    public function test_waits_with_a_real_pause_by_default(): void
    {
        $this->disk->acceptUploads = true;
        $this->disk->hiddenFor = 1;
        $started = hrtime(true);

        new YandexDiskAdapter($this->disk, $this->disk)->write('a.txt', 'x', new Config());

        self::assertGreaterThanOrEqual(0.45, (hrtime(true) - $started) / 1e9);
    }

    public function test_writes_a_stream_without_reading_it_whole(): void
    {
        $this->adapter()->writeStream('a.txt', $this->resource('contents'), new Config());

        self::assertSame('contents', (string) $this->disk->memory->download('app:/a.txt'));
    }

    // Reading

    public function test_reads_a_stream_with_a_resource_under_it_without_copying(): void
    {
        $this->disk->memory->upload('app:/a.txt', $this->resource('contents'));
        $resource = $this->resource('contents');
        $this->disk->download = Stream::create($resource);

        $read = $this->adapter()->readStream('a.txt');

        self::assertSame($resource, $read);
    }

    public function test_copies_a_stream_without_a_resource_in_chunks_into_a_temporary_stream(): void
    {
        $contents = str_repeat('0123456789abcdef', 300_000); // 4.8 MB: over the 2 MB kept in memory
        $this->disk->memory->upload('app:/a.txt', $this->resource('x'));
        $this->disk->download = new UndetachableStream(new ChunkOnlyStream($contents));

        $read = $this->adapter()->readStream('a.txt');

        self::assertSame('php://temp/maxmemory:2097152', stream_get_meta_data($read)['uri'] ?? null);
        self::assertSame(0, ftell($read));
        self::assertSame(md5($contents), md5((string) stream_get_contents($read)));
    }

    public function test_reads_a_string_through_the_stream(): void
    {
        $this->disk->memory->upload('app:/a.txt', $this->resource('x'));
        $this->disk->download = new UndetachableStream(new ChunkOnlyStream('contents'));

        self::assertSame('contents', $this->adapter()->read('a.txt'));
    }

    /**
     * @return iterable<string, array{Closure(): StreamInterface}>
     */
    public static function broken_downloads(): iterable
    {
        yield 'reading fails' => [static function (): StreamInterface {
            $stream = self::createStub(StreamInterface::class);
            $stream->method('eof')->willReturn(false);
            $stream->method('read')->willThrowException(new RuntimeException('Connection reset.'));

            return $stream;
        }];
        yield 'an empty read before the end' => [static function (): StreamInterface {
            $stream = self::createStub(StreamInterface::class);
            $stream->method('eof')->willReturn(false);
            $stream->method('read')->willReturn('');

            return $stream;
        }];
        yield 'shorter than announced' => [static function (): StreamInterface {
            $stream = self::createStub(StreamInterface::class);
            $stream->method('getSize')->willReturn(100);
            $stream->method('eof')->willReturn(true);
            $stream->method('read')->willReturnOnConsecutiveCalls('only 20 bytes here..', '');

            return $stream;
        }];
    }

    /**
     * @param Closure(): StreamInterface $stream
     */
    #[DataProvider('broken_downloads')]
    public function test_a_broken_download_is_unable_to_read(Closure $stream): void
    {
        $this->disk->memory->upload('app:/a.txt', $this->resource('x'));
        $this->disk->download = $stream();

        $this->expectException(UnableToReadFile::class);

        $this->adapter()->readStream('a.txt');
    }

    public function test_a_stream_that_claims_a_resource_but_detaches_none_is_unable_to_read(): void
    {
        $this->disk->memory->upload('app:/a.txt', $this->resource('x'));
        $stream = self::createStub(StreamInterface::class);
        $stream->method('getMetadata')->willReturn('STDIO');
        $stream->method('detach')->willReturn(null);
        $this->disk->download = $stream;

        $this->failure(fn() => $this->adapter()->readStream('a.txt'), UnableToReadFile::class);
    }

    /**
     * @return iterable<string, array{Closure(YandexDiskAdapter): mixed}>
     */
    public static function reads(): iterable
    {
        yield 'read' => [static fn(YandexDiskAdapter $adapter): string => $adapter->read('d')];
        yield 'readStream' => [static function (YandexDiskAdapter $adapter): void {
            fclose($adapter->readStream('d'));
        }];
    }

    /**
     * @param Closure(YandexDiskAdapter): mixed $read
     */
    #[DataProvider('reads')]
    public function test_refuses_to_read_a_folder_before_downloading_it(Closure $read): void
    {
        // The API would send a zip archive of the whole folder.
        $this->disk->memory->createFolder('app:/d');

        $this->failure(fn() => $read($this->adapter()), UnableToReadFile::class);

        self::assertSame(['get app:/d'], $this->disk->calls);
    }

    // Folders, deleting, copying and moving

    public function test_creates_a_folder_with_its_parents(): void
    {
        $this->adapter()->createDirectory('a/b', new Config());

        self::assertSame(['createFolder app:/a/b recursive'], $this->disk->calls);
        self::assertTrue($this->disk->memory->get('app:/a/b')->isFolder());
    }

    public function test_a_file_in_place_of_a_folder_is_unable_to_create(): void
    {
        $this->disk->memory->upload('app:/a', $this->resource('x'));

        $this->failure(fn() => $this->adapter()->createDirectory('a', new Config()), UnableToCreateDirectory::class);
    }

    public function test_deletes_for_good_by_default(): void
    {
        $this->disk->memory->upload('app:/a.txt', $this->resource('x'));
        $this->disk->memory->createFolder('app:/d');

        $this->adapter()->delete('a.txt');
        $this->adapter()->deleteDirectory('d');

        self::assertSame(['get app:/a.txt', 'delete app:/a.txt permanently md5', 'delete app:/d permanently'], $this->disk->calls);
    }

    public function test_refuses_to_delete_a_folder_as_a_file(): void
    {
        $this->disk->memory->createFolder('app:/d');
        $this->disk->memory->upload('app:/d/inside.txt', $this->resource('x'));

        $this->failure(fn() => $this->adapter()->delete('d'), UnableToDeleteFile::class);

        self::assertTrue($this->disk->memory->exists('app:/d/inside.txt'));
        self::assertSame(['get app:/d'], $this->disk->calls);
    }

    public function test_deleting_a_missing_file_does_nothing(): void
    {
        $this->adapter()->delete('missing.txt');

        self::assertSame(['get app:/missing.txt'], $this->disk->calls);
    }

    public function test_keeps_a_file_replaced_between_the_check_and_the_deletion(): void
    {
        $this->disk->memory->upload('app:/a.txt', $this->resource('old'));
        $this->disk->beforeDelete = function (): void {
            $this->disk->memory->upload('app:/a.txt', $this->resource('new'), true);
        };

        $this->failure(fn() => $this->adapter()->delete('a.txt'), UnableToDeleteFile::class);

        self::assertSame('new', (string) $this->disk->memory->download('app:/a.txt'));
    }

    public function test_deletes_to_the_trash_when_asked(): void
    {
        $this->disk->memory->upload('app:/a.txt', $this->resource('x'));
        $this->disk->memory->createFolder('app:/d');
        $adapter = new YandexDiskAdapter($this->disk, $this->disk, trash: true);

        $adapter->delete('a.txt');
        $adapter->deleteDirectory('d');

        self::assertSame(['get app:/a.txt', 'delete app:/a.txt to the Trash md5', 'delete app:/d to the Trash'], $this->disk->calls);
    }

    public function test_deleting_a_missing_folder_does_nothing(): void
    {
        $this->adapter()->deleteDirectory('missing');

        self::assertSame(['delete app:/missing permanently'], $this->disk->calls);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function roots(): iterable
    {
        yield 'empty' => [''];
        yield 'slash' => ['/'];
        yield 'dot' => ['.'];
        yield 'dot and slash' => ['./'];
    }

    #[DataProvider('roots')]
    public function test_refuses_to_delete_the_root(string $root): void
    {
        $this->disk->memory->upload('app:/a.txt', $this->resource('x'));

        $this->failure(fn() => $this->adapter()->deleteDirectory($root), UnableToDeleteDirectory::class);

        self::assertSame([], $this->disk->calls);
        self::assertTrue($this->disk->memory->exists('app:/a.txt'));
    }

    public function test_refuses_to_delete_a_custom_root(): void
    {
        $adapter = new YandexDiskAdapter($this->disk, $this->disk, 'disk:/backups');

        $this->failure(fn() => $adapter->deleteDirectory('/'), UnableToDeleteDirectory::class);

        self::assertSame([], $this->disk->calls);
    }

    public function test_copies_and_moves_with_overwrite_creating_the_parents(): void
    {
        $this->disk->memory->upload('app:/a.txt', $this->resource('x'));

        $this->adapter()->copy('a.txt', 'c/d/b.txt', new Config());
        $this->adapter()->move('a.txt', 'e/f.txt', new Config());

        self::assertSame([
            'get app:/a.txt',
            'get app:/c/d/b.txt',
            'copy app:/a.txt app:/c/d/b.txt overwrite',
            'createFolder app:/c/d recursive',
            'copy app:/a.txt app:/c/d/b.txt overwrite',
            'get app:/a.txt',
            'get app:/e/f.txt',
            'move app:/a.txt app:/e/f.txt overwrite',
            'createFolder app:/e recursive',
            'move app:/a.txt app:/e/f.txt overwrite',
        ], $this->disk->calls);
        self::assertSame('x', (string) $this->disk->memory->download('app:/c/d/b.txt'));
        self::assertSame('x', (string) $this->disk->memory->download('app:/e/f.txt'));
        self::assertFalse($this->disk->memory->exists('app:/a.txt'));
    }

    public function test_copying_or_moving_a_file_onto_itself_does_nothing(): void
    {
        $this->disk->memory->upload('app:/a.txt', $this->resource('x'));

        $this->adapter()->copy('a.txt', '/a.txt', new Config());
        $this->adapter()->move('./a.txt', 'a.txt', new Config());

        self::assertSame(['get app:/a.txt', 'get app:/a.txt'], $this->disk->calls);
        self::assertSame('x', (string) $this->disk->memory->download('app:/a.txt'));
    }

    /**
     * @return iterable<string, array{Closure(YandexDiskAdapter, string, string): void, class-string<\Throwable>}>
     */
    public static function relocations(): iterable
    {
        yield 'copy' => [static function (YandexDiskAdapter $adapter, string $from, string $to): void {
            $adapter->copy($from, $to, new Config());
        }, UnableToCopyFile::class];
        yield 'move' => [static function (YandexDiskAdapter $adapter, string $from, string $to): void {
            $adapter->move($from, $to, new Config());
        }, UnableToMoveFile::class];
    }

    /**
     * @param Closure(YandexDiskAdapter, string, string): void $relocate
     * @param class-string<\Throwable>                         $expected
     */
    #[DataProvider('relocations')]
    public function test_a_missing_source_fails_even_onto_itself(Closure $relocate, string $expected): void
    {
        $e = $this->failure(fn() => $relocate($this->adapter(), 'a.txt', 'a.txt'), $expected);

        self::assertInstanceOf(\Voyanara\YandexDisk\Shared\Application\Exception\NotFound::class, $e->getPrevious());
    }

    /**
     * @param Closure(YandexDiskAdapter, string, string): void $relocate
     * @param class-string<\Throwable>                         $expected
     */
    #[DataProvider('relocations')]
    public function test_refuses_a_folder_as_the_source(Closure $relocate, string $expected): void
    {
        $this->disk->memory->createFolder('app:/d');

        $e = $this->failure(fn() => $relocate($this->adapter(), 'd', 'e'), $expected);

        self::assertStringEndsWith('because the source is a folder.', $e->getMessage());
        self::assertSame(['get app:/d'], $this->disk->calls);
        self::assertFalse($this->disk->memory->exists('app:/e'));
    }

    /**
     * @param Closure(YandexDiskAdapter, string, string): void $relocate
     * @param class-string<\Throwable>                         $expected
     */
    #[DataProvider('relocations')]
    public function test_refuses_to_overwrite_a_folder(Closure $relocate, string $expected): void
    {
        // With overwrite the Disk would replace the folder and everything in it by the file.
        $this->disk->memory->upload('app:/a.txt', $this->resource('x'));
        $this->disk->memory->createFolder('app:/d');
        $this->disk->memory->upload('app:/d/keep.txt', $this->resource('keep'));

        $e = $this->failure(fn() => $relocate($this->adapter(), 'a.txt', 'd'), $expected);

        self::assertStringEndsWith('because the destination is a folder.', $e->getMessage());

        self::assertSame(['get app:/a.txt', 'get app:/d'], $this->disk->calls);
        self::assertTrue($this->disk->memory->exists('app:/d/keep.txt'));
        self::assertTrue($this->disk->memory->exists('app:/a.txt'));
    }

    // Paths and the root

    public function test_uses_the_root_as_a_prefix(): void
    {
        $adapter = new YandexDiskAdapter($this->disk, $this->disk, 'disk:/backups', sleeper: $this->sleeper);

        $adapter->write('db/a.sql', 'x', new Config());

        self::assertTrue($this->disk->memory->exists('disk:/backups/db/a.sql'));
        self::assertFalse($this->disk->memory->exists('app:/db/a.sql'));
        self::assertTrue($adapter->fileExists('db/a.sql'));
    }

    public function test_takes_the_root_as_a_path(): void
    {
        $adapter = new YandexDiskAdapter($this->disk, $this->disk, Path::fromString('/backups'));

        $adapter->createDirectory('x', new Config());

        self::assertSame(['createFolder disk:/backups/x recursive'], $this->disk->calls);
    }

    public function test_refuses_a_malformed_root(): void
    {
        $this->expectException(InvalidValue::class);

        new YandexDiskAdapter($this->disk, $this->disk, 'trash:/');
    }

    public function test_normalises_paths_like_flysystem(): void
    {
        $this->adapter()->write('/a//b/./c/../d.txt', 'x', new Config());

        self::assertTrue($this->disk->memory->exists('app:/a/b/d.txt'));
    }

    public function test_refuses_a_path_outside_the_root(): void
    {
        $this->expectException(PathTraversalDetected::class);

        $this->adapter()->write('../a.txt', 'x', new Config());
    }

    public function test_the_root_is_a_directory_and_not_a_file(): void
    {
        self::assertTrue($this->adapter()->directoryExists(''));
        self::assertFalse($this->adapter()->fileExists('/'));
    }

    public function test_a_file_is_not_a_directory_and_a_directory_is_not_a_file(): void
    {
        $this->disk->memory->upload('app:/a.txt', $this->resource('x'));
        $this->disk->memory->createFolder('app:/d');

        self::assertFalse($this->adapter()->directoryExists('a.txt'));
        self::assertFalse($this->adapter()->fileExists('d'));
    }

    // Listing

    public function test_lists_lazily_with_paths_from_the_request_and_attributes(): void
    {
        $this->disk->memory->createFolder('app:/docs/sub', true);
        $this->disk->memory->upload('app:/docs/a.txt', $this->resource('abc'));
        $this->disk->memory->upload('app:/docs/sub/b.svg', $this->resource('<svg/>'));

        $listing = $this->adapter()->listContents('/docs/', true);
        self::assertSame([], $this->disk->calls, 'Nothing is requested before the listing is read.');

        $items = [];
        foreach ($listing as $item) {
            self::assertInstanceOf(StorageAttributes::class, $item);
            $items[$item->path()] = $item;
        }

        self::assertSame(['docs/sub', 'docs/sub/b.svg', 'docs/a.txt'], array_keys($items));
        self::assertInstanceOf(DirectoryAttributes::class, $items['docs/sub']);
        $file = $items['docs/a.txt'];
        self::assertInstanceOf(FileAttributes::class, $file);
        self::assertSame(3, $file->fileSize());
        self::assertSame('text/plain', $file->mimeType());
        self::assertIsInt($file->lastModified());
        self::assertIsInt($items['docs/sub']->lastModified());
        self::assertNull($file->visibility());
    }

    public function test_lists_shallow_without_going_into_folders(): void
    {
        $this->disk->memory->createFolder('app:/sub/deeper', true);

        $paths = array_map(static fn(StorageAttributes $item): string => $item->path(), [...$this->adapter()->listContents('', false)]);

        self::assertSame(['sub'], $paths);
        self::assertSame(['list app:/'], $this->disk->calls);
    }

    public function test_a_missing_folder_lists_nothing(): void
    {
        self::assertSame([], [...$this->adapter()->listContents('missing', true)]);
    }

    public function test_a_folder_that_disappears_while_listing_is_unable_to_list(): void
    {
        $this->disk->memory->createFolder('app:/docs');
        $this->disk->memory->upload('app:/docs/a.txt', $this->resource('x'));
        $this->disk->memory->upload('app:/docs/b.txt', $this->resource('x'));
        $this->disk->lateListFailure = $gone = new \Voyanara\YandexDisk\Shared\Application\Exception\NotFound(404, 'DiskNotFoundError', 'Resource not found.', null, [], 'GET /v1/disk/resources');
        $items = [];

        $e = $this->failure(function () use (&$items): void {
            foreach ($this->adapter()->listContents('docs', false) as $item) {
                $items[] = $item->path();
            }
        }, UnableToListContents::class);

        self::assertSame(['docs/a.txt'], $items, 'The items before the failure were listed.');
        self::assertSame($gone, $e->getPrevious());
    }

    public function test_a_failure_while_listing_deep_is_reported_once(): void
    {
        $this->disk->memory->createFolder('app:/sub');
        $failure = new ApiError(500, 'InternalServerError', null, null, [], 'GET /v1/disk/resources');
        $listing = $this->adapter()->listContents('', true);
        $items = [];

        try {
            foreach ($listing as $item) {
                $items[] = $item->path();
                $this->disk->failures['list'] = [$failure];
            }

            self::fail('Expected UnableToListContents');
        } catch (UnableToListContents $e) {
            self::assertSame(['sub'], $items);
            self::assertSame($failure, $e->getPrevious());
        }
    }

    // Metadata and checksums

    public function test_reads_metadata_of_a_file(): void
    {
        $this->disk->memory->upload('app:/a.txt', $this->resource('abc'));
        $adapter = $this->adapter();

        self::assertSame(3, $adapter->fileSize('a.txt')->fileSize());
        self::assertSame('text/plain', $adapter->mimeType('a.txt')->mimeType());
        self::assertSame($this->disk->memory->get('app:/a.txt')->modified->getTimestamp(), $adapter->lastModified('a.txt')->lastModified());
        self::assertSame('a.txt', $adapter->lastModified('a.txt')->path());
    }

    /**
     * @return iterable<string, array{Closure(YandexDiskAdapter): mixed}>
     */
    public static function metadata(): iterable
    {
        yield 'size' => [static fn(YandexDiskAdapter $adapter): FileAttributes => $adapter->fileSize('a.txt')];
        yield 'MIME type' => [static fn(YandexDiskAdapter $adapter): FileAttributes => $adapter->mimeType('a.txt')];
    }

    /**
     * @param Closure(YandexDiskAdapter): mixed $read
     */
    #[DataProvider('metadata')]
    public function test_metadata_the_disk_did_not_report_is_unable_to_retrieve(Closure $read): void
    {
        $this->disk->answers['app:/a.txt'] = $this->file(md5: null, sha256: null);

        $this->failure(fn() => $read($this->adapter()), UnableToRetrieveMetadata::class);
    }

    /**
     * @return iterable<string, array{Closure(YandexDiskAdapter): mixed}>
     */
    public static function file_metadata(): iterable
    {
        yield from self::metadata();
        yield 'last modified' => [static fn(YandexDiskAdapter $adapter): FileAttributes => $adapter->lastModified('a.txt')];
    }

    /**
     * @param Closure(YandexDiskAdapter): mixed $read
     */
    #[DataProvider('file_metadata')]
    public function test_metadata_of_a_folder_is_unable_to_retrieve(Closure $read): void
    {
        $this->disk->memory->createFolder('app:/a.txt');

        $this->failure(fn() => $read($this->adapter()), UnableToRetrieveMetadata::class);
    }

    public function test_visibility_is_not_supported(): void
    {
        $this->disk->memory->upload('app:/a.txt', $this->resource('x'));

        $e = $this->failure(fn(): \League\Flysystem\FileAttributes => $this->adapter()->visibility('a.txt'), UnableToRetrieveMetadata::class);

        self::assertStringContainsString('not supported', $e->getMessage());
        self::assertSame([], $this->disk->calls);
    }

    public function test_gives_md5_by_default_and_sha256_when_asked(): void
    {
        $this->disk->memory->upload('app:/a.txt', $this->resource('foobar'));
        $adapter = $this->adapter();

        self::assertSame(md5('foobar'), $adapter->checksum('a.txt', new Config()));
        self::assertSame(md5('foobar'), $adapter->checksum('a.txt', new Config(['checksum_algo' => 'md5'])));
        self::assertSame(hash('sha256', 'foobar'), $adapter->checksum('a.txt', new Config(['checksum_algo' => 'sha256'])));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unsupported_algorithms(): iterable
    {
        yield 'crc32c' => ['crc32c'];
        yield 'sha1' => ['sha1'];
        yield 'upper case' => ['MD5'];
        yield 'not a string' => [5];
    }

    #[DataProvider('unsupported_algorithms')]
    public function test_other_checksum_algorithms_are_not_supported(mixed $algorithm): void
    {
        $this->expectException(ChecksumAlgoIsNotSupported::class);

        try {
            $this->adapter()->checksum('a.txt', new Config(['checksum_algo' => $algorithm]));
        } finally {
            self::assertSame([], $this->disk->calls, 'Nothing is requested for an algorithm that is not supported.');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function algorithms(): iterable
    {
        yield 'md5' => ['md5'];
        yield 'sha256' => ['sha256'];
    }

    #[DataProvider('algorithms')]
    public function test_a_checksum_the_disk_did_not_report_is_unable_to_provide(string $algorithm): void
    {
        $this->disk->answers['app:/a.txt'] = $this->file(md5: null, sha256: null);

        $this->failure(fn(): string => $this->adapter()->checksum('a.txt', new Config(['checksum_algo' => $algorithm])), UnableToProvideChecksum::class);
    }

    public function test_a_checksum_of_a_missing_file_keeps_the_cause(): void
    {
        $e = $this->failure(fn(): string => $this->adapter()->checksum('a.txt', new Config()), UnableToProvideChecksum::class);

        self::assertInstanceOf(\Voyanara\YandexDisk\Shared\Application\Exception\NotFound::class, $e->getPrevious());
    }

    // Failures of the SDK

    /**
     * @return iterable<string, array{Closure(YandexDiskAdapter): mixed, class-string<\Throwable>}>
     */
    public static function operations(): iterable
    {
        yield 'fileExists' => [static fn(YandexDiskAdapter $a): bool => $a->fileExists('a.txt'), UnableToCheckFileExistence::class];
        yield 'directoryExists' => [static fn(YandexDiskAdapter $a): bool => $a->directoryExists('a'), UnableToCheckDirectoryExistence::class];
        yield 'write' => [static function (YandexDiskAdapter $a): void {
            $a->write('a.txt', 'x', new Config());
        }, UnableToWriteFile::class];
        yield 'writeStream' => [static function (YandexDiskAdapter $a): void {
            $a->writeStream('a.txt', self::stream('x'), new Config());
        }, UnableToWriteFile::class];
        yield 'read' => [static fn(YandexDiskAdapter $a): string => $a->read('a.txt'), UnableToReadFile::class];
        yield 'readStream' => [static function (YandexDiskAdapter $a): void {
            fclose($a->readStream('a.txt'));
        }, UnableToReadFile::class];
        yield 'delete' => [static function (YandexDiskAdapter $a): void {
            $a->delete('a.txt');
        }, UnableToDeleteFile::class];
        yield 'deleteDirectory' => [static function (YandexDiskAdapter $a): void {
            $a->deleteDirectory('a');
        }, UnableToDeleteDirectory::class];
        yield 'createDirectory' => [static function (YandexDiskAdapter $a): void {
            $a->createDirectory('a', new Config());
        }, UnableToCreateDirectory::class];
        yield 'mimeType' => [static fn(YandexDiskAdapter $a): FileAttributes => $a->mimeType('a.txt'), UnableToRetrieveMetadata::class];
        yield 'fileSize' => [static fn(YandexDiskAdapter $a): FileAttributes => $a->fileSize('a.txt'), UnableToRetrieveMetadata::class];
        yield 'lastModified' => [static fn(YandexDiskAdapter $a): FileAttributes => $a->lastModified('a.txt'), UnableToRetrieveMetadata::class];
        yield 'listContents' => [static fn(YandexDiskAdapter $a): array => [...$a->listContents('a', false)], UnableToListContents::class];
        yield 'copy' => [static function (YandexDiskAdapter $a): void {
            $a->copy('a.txt', 'b.txt', new Config());
        }, UnableToCopyFile::class];
        yield 'move' => [static function (YandexDiskAdapter $a): void {
            $a->move('a.txt', 'b.txt', new Config());
        }, UnableToMoveFile::class];
        yield 'checksum' => [static fn(YandexDiskAdapter $a): string => $a->checksum('a.txt', new Config()), UnableToProvideChecksum::class];
    }

    /**
     * @param Closure(YandexDiskAdapter): mixed $operation
     * @param class-string<\Throwable>          $expected
     */
    #[DataProvider('operations')]
    public function test_a_failure_of_the_disk_becomes_a_flysystem_exception_with_the_cause(Closure $operation, string $expected): void
    {
        $this->disk->failure = $failure = new ApiError(500, 'InternalServerError', 'Something went wrong.', null, [], 'GET /v1/disk/resources');

        $e = $this->failure(fn() => $operation($this->adapter()), $expected);

        self::assertSame($failure, $e->getPrevious());
    }

    /**
     * @param Closure(YandexDiskAdapter): mixed $operation
     * @param class-string<\Throwable>          $expected
     */
    #[DataProvider('operations')]
    public function test_a_name_the_disk_refuses_becomes_a_flysystem_exception_with_the_cause(Closure $operation, string $expected): void
    {
        // A root one character short of the limit of 32760 characters: every path below it is too long.
        $root = 'app:' . str_repeat('/' . str_repeat('a', 255), 127) . '/' . str_repeat('b', 246);
        $adapter = new YandexDiskAdapter($this->disk, $this->disk, $root, sleeper: $this->sleeper);

        $e = $this->failure(fn() => $operation($adapter), $expected);

        self::assertInstanceOf(InvalidValue::class, $e->getPrevious());
        self::assertSame([], $this->disk->calls);
    }

    // Helpers

    private function adapter(): YandexDiskAdapter
    {
        return new YandexDiskAdapter($this->disk, $this->disk, sleeper: $this->sleeper);
    }

    /**
     * @template T of \Throwable
     *
     * @param class-string<T> $expected
     *
     * @return T
     */
    private function failure(Closure $operation, string $expected): \Throwable
    {
        try {
            $operation();
        } catch (\Throwable $e) {
            self::assertInstanceOf($expected, $e, (string) $e);

            return $e;
        }

        self::fail('Expected ' . $expected);
    }

    /**
     * @return resource
     */
    private function resource(string $contents)
    {
        return self::stream($contents);
    }

    /**
     * @return resource
     */
    private static function stream(string $contents)
    {
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    /**
     * A non-seekable resource with the contents, like a pipe from a process.
     *
     * @return resource
     */
    private function pipe(string $contents)
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$reader, $writer] = $pair;
        fwrite($writer, $contents);
        fclose($writer);
        self::assertFalse(stream_get_meta_data($reader)['seekable']);

        return $reader;
    }

    private function conflict(string $error): Conflict
    {
        return new Conflict(409, $error, 'Conflict.', null, [], 'GET /v1/disk/resources/upload');
    }

    private function file(?string $md5, ?string $sha256): DiskResource
    {
        $now = new DateTimeImmutable();

        return new DiskResource(Path::fromString('app:/a.txt'), ResourceType::File, 'a.txt', $now, $now, md5: $md5, sha256: $sha256);
    }
}
