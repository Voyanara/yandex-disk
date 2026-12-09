<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Flysystem;

use Closure;
use Generator;
use League\Flysystem\ChecksumAlgoIsNotSupported;
use League\Flysystem\ChecksumProvider;
use League\Flysystem\Config;
use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\PathNormalizer;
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
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\WhitespacePathNormalizer;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Disk\Domain\DiskResource;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\UploadStatus;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Shared\Application\Exception\YandexDiskFailed;
use Voyanara\YandexDisk\Shared\Application\Sleeper;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Flysystem v3 adapter: Yandex Disk as a filesystem, on top of the SDK.
 *
 *     $disk = YandexDisk::create($_ENV['YANDEX_DISK_TOKEN']);
 *     $filesystem = new Filesystem(new YandexDiskAdapter($disk->resources(), $disk->transfers()));
 *
 * Writing overwrites an existing file and creates missing folders; copying and moving overwrite the destination and
 * create its folders too. Bodies are streamed both ways.
 *
 * Differences from the Flysystem contract and from the SDK:
 * - visibility is not supported: visibility() and setVisibility() fail, and the "visibility" option is ignored (it
 *   never publishes files; publish them with the SDK);
 * - delete() and deleteDirectory() delete for good, while the SDK and the API move to the Trash by default: pass
 *   $trash = true to keep the Trash. deleteDirectory() refuses the root;
 * - a file of an unknown type has the MIME type "application/octet-stream" instead of none;
 * - checksums: "md5" (default) and "sha256" as reported by the Disk, without downloading the file;
 * - reading, copying, moving and deleting check the type first (one more request): a folder is refused instead of
 *   being downloaded as a zip archive, replaced by a file or deleted as a file. delete() of a file then passes its
 *   md5, with the md5 check when the Disk reports a checksum (without one the file is deleted unchecked).
 *
 * Listings are lazy and paged by offset, like the API: deleting or adding items while iterating a folder of more
 * than one page (100 items) skips or repeats items. Collect the listing first when you change the folder:
 * iterator_to_array($adapter->listContents(...)) or $filesystem->listContents(...)->toArray().
 *
 * @see https://flysystem.thephpleague.com/docs/
 * @see https://yandex.ru/dev/disk-api/doc/ru/
 */
final readonly class YandexDiskAdapter implements FilesystemAdapter, ChecksumProvider
{
    private const string PARENT_MISSING = 'DiskPathDoesntExistsError';
    private const float WAIT_PAUSE = 0.5;
    private const float WAIT_LIMIT = 10.0;
    private const int CHUNK = 65536;
    private const string BUFFER = 'php://temp/maxmemory:2097152';

    private Path $root;
    private Sleeper $sleeper;
    private PathNormalizer $paths;

    /**
     * @param string|Path  $root    the folder that holds every Flysystem path: "app:/" (the folder of the application,
     *                              by default), "disk:/" (the whole Disk) or any folder below them
     * @param bool         $trash   delete() and deleteDirectory() move to the Trash instead of deleting for good
     * @param Sleeper|null $sleeper pauses while an accepted (202) upload is not visible yet; by default usleep()
     *
     * @throws InvalidValue for a malformed root
     */
    public function __construct(
        private Resources $resources,
        private Transfers $transfers,
        string|Path $root = 'app:/',
        private bool $trash = false,
        ?Sleeper $sleeper = null,
    ) {
        $this->root = $root instanceof Path ? $root : Path::fromString($root);
        // SystemSleeper is Infrastructure, which this outer adapter must not use (tests/Architecture); the pauses here
        // are half a second, so usleep() is enough.
        $this->sleeper = $sleeper ?? new class implements Sleeper {
            public function sleep(float $seconds): void
            {
                usleep((int) round($seconds * 1_000_000));
            }
        };
        $this->paths = new WhitespacePathNormalizer();
    }

    /**
     * @throws UnableToCheckFileExistence
     */
    public function fileExists(string $path): bool
    {
        try {
            return $this->resources->get($this->location($path))->isFile();
        } catch (NotFound) {
            return false;
        } catch (YandexDiskFailed|InvalidValue $e) {
            throw UnableToCheckFileExistence::forLocation($path, $e);
        }
    }

    /**
     * @throws UnableToCheckDirectoryExistence
     */
    public function directoryExists(string $path): bool
    {
        try {
            return $this->resources->get($this->location($path))->isFolder();
        } catch (NotFound) {
            return false;
        } catch (YandexDiskFailed|InvalidValue $e) {
            throw UnableToCheckDirectoryExistence::forLocation($path, $e);
        }
    }

    /**
     * @throws UnableToWriteFile
     */
    public function write(string $path, string $contents, Config $config): void
    {
        $buffer = fopen('php://temp', 'w+b');
        $buffered = $buffer !== false && fwrite($buffer, $contents) === \strlen($contents) && rewind($buffer);

        try {
            $this->upload($path, $buffered ? $buffer : throw UnableToWriteFile::atLocation($path, 'Cannot keep the contents in a temporary stream.'));
        } finally {
            if (\is_resource($buffer)) {
                fclose($buffer);
            }
        }
    }

    /**
     * @param resource $contents sent from its current position; it stays open
     *
     * @throws UnableToWriteFile
     */
    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->upload($path, $contents);
    }

    /**
     * @throws UnableToReadFile
     */
    public function read(string $path): string
    {
        $stream = $this->readStream($path);

        try {
            $contents = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        return $contents === false ? throw UnableToReadFile::fromLocation($path, 'Cannot read the download.') : $contents;
    }

    /**
     * The stream of the HTTP client when it has a PHP stream under it; otherwise a copy in php://temp (memory up to
     * 2 MB, then a temporary file). A folder is refused: the API would send a zip archive of all of it.
     *
     * @return resource
     *
     * @throws UnableToReadFile
     */
    public function readStream(string $path)
    {
        try {
            $location = $this->location($path);
            if ($this->resources->get($location)->isFolder()) {
                throw UnableToReadFile::fromLocation($path, 'It is a folder.');
            }

            $download = $this->transfers->download($location);
        } catch (YandexDiskFailed|InvalidValue $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }

        // PSR-7: after detach() a stream is unusable, whatever it returned; so ask first whether a PHP stream is under it.
        if ($download->getMetadata('stream_type') === null) {
            return $this->buffer($download, $path);
        }

        $resource = $download->detach();

        return \is_resource($resource) ? $resource : throw UnableToReadFile::fromLocation($path, 'The download stream gave no PHP stream.');
    }

    /**
     * Deletes a file for good, or moves it to the Trash with $trash. A missing file is not an error. The type is
     * checked first; the delete then carries the md5 of that file when the Disk reports a checksum, so a file put there
     * meanwhile survives. Without a reported checksum the file is deleted without this check.
     *
     * @throws UnableToDeleteFile
     */
    public function delete(string $path): void
    {
        try {
            $location = $this->location($path);
            $file = $this->resources->get($location);
            if ($file->isFolder()) {
                throw UnableToDeleteFile::atLocation($path, 'It is a folder: use deleteDirectory().');
            }

            // The checksum makes the Disk delete only the file checked above, not one put there meanwhile; when the Disk
            // reports no md5 (null), the file is deleted without the check.
            $this->resources->delete($location, !$this->trash, $file->md5);
        } catch (NotFound) {
        } catch (YandexDiskFailed|InvalidValue $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    /**
     * Deletes a folder with its contents for good, or moves it to the Trash with $trash. A missing folder is not an
     * error; the root is refused.
     *
     * @throws UnableToDeleteDirectory
     */
    public function deleteDirectory(string $path): void
    {
        try {
            $location = $this->location($path);
            if ($location->equals($this->root)) {
                throw UnableToDeleteDirectory::atLocation($path, 'Refusing to delete the root: it would delete everything in it.');
            }

            $this->resources->delete($location, !$this->trash);
        } catch (NotFound) {
        } catch (YandexDiskFailed|InvalidValue $e) {
            throw UnableToDeleteDirectory::atLocation($path, $e->getMessage(), $e);
        }
    }

    /**
     * Creates a folder with its missing parents; an existing folder is not an error.
     *
     * @throws UnableToCreateDirectory
     */
    public function createDirectory(string $path, Config $config): void
    {
        try {
            $this->resources->createFolder($this->location($path), true);
        } catch (YandexDiskFailed|InvalidValue $e) {
            throw UnableToCreateDirectory::atLocation($path, $e->getMessage(), $e);
        }
    }

    /**
     * Not supported: Yandex Disk has no visibility (files are published with the SDK instead).
     *
     * @throws UnableToSetVisibility always
     */
    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'Visibility is not supported by Yandex Disk.');
    }

    /**
     * Not supported: Yandex Disk has no visibility.
     *
     * @throws UnableToRetrieveMetadata always
     */
    public function visibility(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::visibility($path, 'Visibility is not supported by Yandex Disk.');
    }

    /**
     * @throws UnableToRetrieveMetadata
     */
    public function mimeType(string $path): FileAttributes
    {
        $type = FileAttributes::ATTRIBUTE_MIME_TYPE;

        return new FileAttributes($path, mimeType: $this->file($path, $type)->mimeType ?? throw $this->unreported($path, $type));
    }

    /**
     * @throws UnableToRetrieveMetadata
     */
    public function lastModified(string $path): FileAttributes
    {
        return new FileAttributes($path, lastModified: $this->file($path, FileAttributes::ATTRIBUTE_LAST_MODIFIED)->modified->getTimestamp());
    }

    /**
     * @throws UnableToRetrieveMetadata
     */
    public function fileSize(string $path): FileAttributes
    {
        $type = FileAttributes::ATTRIBUTE_FILE_SIZE;

        return new FileAttributes($path, $this->file($path, $type)->size ?? throw $this->unreported($path, $type));
    }

    /**
     * Lazily, page by page; a missing folder lists nothing. Paths are built from $path and the names, never taken
     * from the answers (for "app:/" the API answers with "disk:/Приложения/<app>/…").
     *
     * @return Generator<int, StorageAttributes>
     *
     * @throws UnableToListContents while iterating
     */
    public function listContents(string $path, bool $deep): iterable
    {
        $listed = false;

        try {
            $folder = $this->paths->normalizePath($path);
            foreach ($this->resources->list($this->root->child($folder)) as $item) {
                $listed = true;
                $child = $folder === '' ? $item->name : $folder . '/' . $item->name;
                $modified = $item->modified->getTimestamp();
                if ($item->isFile()) {
                    yield new FileAttributes($child, $item->size, null, $modified, $item->mimeType);

                    continue;
                }

                yield new DirectoryAttributes($child, null, $modified);
                if ($deep) {
                    // Not "yield from": it keeps the keys of the inner listing, and iterator_to_array() would drop items.
                    foreach ($this->listContents($child, true) as $nested) {
                        yield $nested;
                    }
                }
            }
        } catch (NotFound $e) {
            // A missing folder lists nothing; one that disappears between pages loses the rest of the listing.
            // @phpstan-ignore if.alwaysFalse (PHPStan does not see that iterating the lazy listing throws too)
            if ($listed) {
                throw UnableToListContents::atLocation($path, $deep, $e);
            }
        } catch (YandexDiskFailed|InvalidValue $e) {
            throw UnableToListContents::atLocation($path, $deep, $e);
        }
    }

    /**
     * Moves a file with overwriting and creates the missing folders of the destination. A folder is refused as the
     * source and as the destination; the same path is a no-op once the file is found.
     *
     * @throws UnableToMoveFile
     */
    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $this->relocate($source, $destination, true, static fn(string $reason): UnableToMoveFile => UnableToMoveFile::because($reason, $source, $destination));
        } catch (YandexDiskFailed|InvalidValue $e) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $e);
        }
    }

    /**
     * Copies a file with overwriting and creates the missing folders of the destination. A folder is refused as the
     * source and as the destination; the same path is a no-op once the file is found.
     *
     * @throws UnableToCopyFile
     */
    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $this->relocate($source, $destination, false, static fn(string $reason): UnableToCopyFile => UnableToCopyFile::because($reason, $source, $destination));
        } catch (YandexDiskFailed|InvalidValue $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e);
        }
    }

    /**
     * The checksum the Disk keeps for a file, without downloading it: "md5" (default) or "sha256", chosen with the
     * "checksum_algo" option.
     *
     * @throws ChecksumAlgoIsNotSupported for any other algorithm
     * @throws UnableToProvideChecksum
     */
    public function checksum(string $path, Config $config): string
    {
        $algorithm = $config->get('checksum_algo', 'md5');
        if ($algorithm !== 'md5' && $algorithm !== 'sha256') {
            throw new ChecksumAlgoIsNotSupported('Yandex Disk provides only the "md5" and "sha256" checksums.');
        }

        try {
            $resource = $this->resources->get($this->location($path));
        } catch (YandexDiskFailed|InvalidValue $e) {
            throw new UnableToProvideChecksum($e->getMessage(), $path, $e);
        }

        if (!$resource->isFile()) {
            throw new UnableToProvideChecksum('It is a folder.', $path);
        }

        return ($algorithm === 'md5' ? $resource->md5 : $resource->sha256)
            ?? throw new UnableToProvideChecksum(\sprintf('Yandex Disk did not report the %s checksum.', $algorithm), $path);
    }

    /**
     * @param resource $contents
     *
     * @throws UnableToWriteFile
     */
    private function upload(string $path, $contents): void
    {
        try {
            $target = $this->location($path);
            $start = \is_resource($contents) ? ftell($contents) : false;
            $status = $this->withParents($target, function () use ($path, $target, $contents, $start): UploadStatus {
                $this->rewind($path, $contents, $start);

                return $this->transfers->upload($target, $contents, true);
            });
        } catch (YandexDiskFailed|InvalidValue $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        }

        if ($status === UploadStatus::Accepted) {
            $this->waitUntilVisible($target);
        }
    }

    /**
     * Puts the stream back where the first upload started, when the failed upload read it.
     *
     * @param resource $contents
     *
     * @throws UnableToWriteFile when it cannot be rewound (a pipe or a socket)
     */
    private function rewind(string $path, $contents, int|false $start): void
    {
        if ($start === false || ftell($contents) === $start) {
            return;
        }

        if (!stream_get_meta_data($contents)['seekable'] || fseek($contents, $start) !== 0) {
            throw UnableToWriteFile::atLocation($path, 'The stream cannot be rewound to send it again after creating the parent folders.');
        }
    }

    /**
     * A 202 upload is stored, but the Disk may show it only a little later: wait for it, so that reading right after
     * writing works. The wait is best effort: after 10 s of pauses, or on a failure, the write still succeeds.
     */
    private function waitUntilVisible(Path $target): void
    {
        for ($waited = 0.0; ; $waited += self::WAIT_PAUSE) {
            try {
                $this->resources->get($target);

                return;
            } catch (NotFound) {
                if ($waited >= self::WAIT_LIMIT) {
                    return;
                }
            } catch (YandexDiskFailed) {
                return;
            }

            $this->sleeper->sleep(self::WAIT_PAUSE);
        }
    }

    /**
     * @param Closure(string): (UnableToCopyFile|UnableToMoveFile) $refuse the exception for a folder as the source
     *                                                                   or the destination
     *
     * @throws YandexDiskFailed|InvalidValue|UnableToCopyFile|UnableToMoveFile
     */
    private function relocate(string $source, string $destination, bool $move, Closure $refuse): void
    {
        $from = $this->location($source);
        $to = $this->location($destination);
        if ($this->resources->get($from)->isFolder()) {
            throw $refuse('the source is a folder.');
        }

        if ($from->equals($to)) {
            return;
        }

        try {
            // With overwrite the Disk would replace the folder and everything in it by the file.
            if ($this->resources->get($to)->isFolder()) {
                throw $refuse('the destination is a folder.');
            }
        } catch (NotFound) {
        }

        $this->withParents($to, function () use ($from, $to, $move): void {
            if ($move) {
                $this->resources->move($from, $to, true);
            } else {
                $this->resources->copy($from, $to, true);
            }
        });
    }

    /**
     * Runs the action; when the Disk answers that the parent folder is missing, creates it with its parents and runs
     * the action once more.
     *
     * @template T
     *
     * @param Closure(): T $action
     *
     * @return T
     *
     * @throws YandexDiskFailed|InvalidValue
     */
    private function withParents(Path $target, Closure $action): mixed
    {
        try {
            return $action();
        } catch (Conflict $e) {
            $parent = $target->parent();
            if ($e->error !== self::PARENT_MISSING || !$parent instanceof Path) {
                throw $e;
            }

            $this->resources->createFolder($parent, true);

            return $action();
        }
    }

    /**
     * Copies a stream without a PHP resource under it into php://temp in chunks, never whole into memory.
     *
     * @return resource
     *
     * @throws UnableToReadFile
     */
    private function buffer(StreamInterface $download, string $path)
    {
        $buffer = fopen(self::BUFFER, 'w+b');

        try {
            $copied = 0;
            while (true) {
                $chunk = $download->read(self::CHUNK);
                if ($chunk === '') {
                    // The read itself moves the stream to its end, so eof() is asked after it.
                    if ($download->eof()) {
                        break;
                    }

                    throw new RuntimeException('The download stopped before its end.');
                }

                $length = \strlen($chunk);
                $written = $buffer !== false ? fwrite($buffer, $chunk) : false;
                $copied += $written === $length ? $length : throw new RuntimeException('Cannot write to a temporary stream.');
            }

            $size = $download->getSize();
            if ($size !== null && $copied < $size) {
                throw new RuntimeException(\sprintf('Got %d of %d bytes.', $copied, $size));
            }
        } catch (RuntimeException $e) {
            if (\is_resource($buffer)) {
                fclose($buffer);
            }

            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        } finally {
            $download->close();
        }

        // An empty download writes nothing, so the stream is checked here as well.
        return $buffer !== false && rewind($buffer) ? $buffer : throw UnableToReadFile::fromLocation($path, 'Cannot open a temporary stream.');
    }

    /**
     * @throws UnableToRetrieveMetadata for a missing file, a folder or a failure
     */
    private function file(string $path, string $type): DiskResource
    {
        try {
            $resource = $this->resources->get($this->location($path));
        } catch (YandexDiskFailed|InvalidValue $e) {
            throw UnableToRetrieveMetadata::create($path, $type, $e->getMessage(), $e);
        }

        return $resource->isFile() ? $resource : throw UnableToRetrieveMetadata::create($path, $type, 'It is a folder.');
    }

    private function unreported(string $path, string $type): UnableToRetrieveMetadata
    {
        return UnableToRetrieveMetadata::create($path, $type, 'Yandex Disk did not report it.');
    }

    /**
     * The Disk path of a Flysystem path, normalised like Flysystem does ("a//b/./c" is "a/b/c").
     *
     * @throws PathTraversalDetected|CorruptedPathDetected for ".." above the root and control characters
     * @throws InvalidValue                                for names or paths the Disk refuses (too long)
     */
    private function location(string $path): Path
    {
        return $this->root->child($this->paths->normalizePath($path));
    }
}
