<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Testing;

use DateTimeImmutable;
use Http\Discovery\Psr17FactoryDiscovery;
use LogicException;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Disk\Domain\DiskResource;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceSort;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Disk\Domain\UploadStatus;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiError;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * A Disk in memory for your tests: files and folders behave like on the real Disk (the same exceptions with the
 * same error codes), checked by the same contract tests as the HTTP implementation.
 *
 *     $disk = new InMemoryDisk();
 *     $service = new BackupService($disk, $disk); // needs Resources and Transfers
 *
 * Differences from the real Disk: "disk:/" and "app:/" are two separate trees; deleting never uses a Trash; folders
 * cannot be downloaded (the real Disk sends a zip); MIME types come from a short list of extensions.
 */
final class InMemoryDisk implements Resources, Transfers
{
    private const string NOT_FOUND = 'DiskNotFoundError';
    private const string FOLDER_EXISTS = 'DiskPathPointsToExistentDirectoryError';
    private const string PARENT_MISSING = 'DiskPathDoesntExistsError';
    private const string ALREADY_EXISTS = 'DiskResourceAlreadyExistsError';
    private const int CHUNK = 65536;

    private const array MIME_TYPES = [
        'txt' => 'text/plain', 'md5' => 'text/plain', 'csv' => 'text/csv', 'md' => 'text/markdown',
        'html' => 'text/html', 'css' => 'text/css', 'js' => 'application/javascript', 'json' => 'application/json',
        'xml' => 'application/xml', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'pdf' => 'application/pdf',
        'zip' => 'application/zip', 'gz' => 'application/gzip', 'sql' => 'application/sql',
    ];

    /** @var array<string, array{type: ResourceType, content: string, created: DateTimeImmutable, modified: DateTimeImmutable}> */
    private array $nodes = [];

    private readonly StreamFactoryInterface $streams;

    public function __construct(?StreamFactoryInterface $streams = null, private readonly ?ClockInterface $clock = null)
    {
        $this->streams = $streams ?? Psr17FactoryDiscovery::findStreamFactory();
    }

    public function get(string|Path $path): DiskResource
    {
        $path = $this->path($path);

        return $this->resource($path, $this->node($path, 'GET /v1/disk/resources'));
    }

    public function list(string|Path $folder, ?ResourceSort $sort = null, int $pageSize = 100): iterable
    {
        if ($pageSize < 1 || $pageSize > 10_000) {
            throw new InvalidValue(\sprintf('Invalid page size %d: expected 1 to 10000.', $pageSize));
        }

        $folder = $this->path($folder);

        return (function () use ($folder, $sort): \Generator {
            if ($this->node($folder, 'GET /v1/disk/resources')['type'] === ResourceType::File) {
                return;
            }

            $children = [];
            foreach ($this->nodes as $key => $node) {
                $child = Path::fromString($key);
                if ($child->parent()?->equals($folder) === true) {
                    $children[] = $this->resource($child, $node);
                }
            }

            usort($children, fn(DiskResource $a, DiskResource $b): int => [$a->isFile(), $this->sortKey($a, $sort)] <=> [$b->isFile(), $this->sortKey($b, $sort)]);
            if ($sort instanceof \Voyanara\YandexDisk\Disk\Domain\ResourceSort && str_starts_with($sort->value, '-')) {
                $folders = array_filter($children, static fn(DiskResource $item): bool => $item->isFolder());
                $files = array_filter($children, static fn(DiskResource $item): bool => $item->isFile());
                $children = [...array_reverse($folders), ...array_reverse($files)];
            }

            foreach ($children as $child) {
                yield $child;
            }
        })();
    }

    public function exists(string|Path $path): bool
    {
        $path = $this->path($path);

        return $path->isRoot() || isset($this->nodes[$path->value]);
    }

    public function createFolder(string|Path $path, bool $recursive = false): void
    {
        $path = $this->path($path);
        $operation = 'PUT /v1/disk/resources';
        if ($recursive) {
            $parent = $path->parent();
            if (!$parent instanceof \Voyanara\YandexDisk\Disk\Domain\Path) {
                return;
            }

            if (!$this->exists($parent)) {
                $this->createFolder($parent, true);
            }

            if ($this->exists($path) && $this->node($path, $operation)['type'] === ResourceType::Folder) {
                return;
            }
        }

        $this->checkFree($path, $operation);
        $now = $this->now();
        $this->nodes[$path->value] = ['type' => ResourceType::Folder, 'content' => '', 'created' => $now, 'modified' => $now];
    }

    public function copy(string|Path $from, string|Path $to, bool $overwrite = false): void
    {
        $this->duplicate($this->path($from), $this->path($to), $overwrite, 'POST /v1/disk/resources/copy');
    }

    public function move(string|Path $from, string|Path $to, bool $overwrite = false): void
    {
        $from = $this->path($from);
        $to = $this->path($to);
        $this->duplicate($from, $to, $overwrite, 'POST /v1/disk/resources/move');
        if (!$from->equals($to)) {
            $this->remove($from);
        }
    }

    public function delete(string|Path $path, bool $permanently = false, ?string $md5 = null): void
    {
        $path = $this->path($path);
        $operation = 'DELETE /v1/disk/resources';
        if ($path->isRoot()) {
            throw new InvalidValue(\sprintf('Refusing to delete the root "%s": it would delete everything in it.', $path->value));
        }

        if ($md5 !== null && preg_match('/\A[0-9a-f]{32}\z/i', $md5) !== 1) {
            throw new InvalidValue('Invalid md5: expected 32 hexadecimal characters.');
        }

        $node = $this->node($path, $operation);
        if ($md5 !== null) {
            if ($node['type'] === ResourceType::Folder) {
                throw new ApiError(400, 'FieldValidationError', 'md5 can be checked only for files.', null, [], $operation);
            }

            if (strtolower($md5) !== md5($node['content'])) {
                throw new Conflict(409, 'DiskResourceMd5MismatchError', 'md5 of the resource does not match.', null, [], $operation);
            }
        }

        $this->remove($path);
    }

    public function upload(string|Path $path, mixed $contents, bool $overwrite = false): UploadStatus
    {
        $path = $this->path($path);
        $operation = 'GET /v1/disk/resources/upload';
        $body = $this->read($contents);
        $existing = $this->nodes[$path->value] ?? null;
        if ($existing !== null && ($existing['type'] === ResourceType::Folder || !$overwrite)) {
            throw $this->conflict($existing['type'] === ResourceType::Folder ? self::FOLDER_EXISTS : self::ALREADY_EXISTS, $path, $operation);
        }

        if ($existing === null) {
            $this->checkFree($path, $operation);
        }

        $now = $this->now();
        $this->nodes[$path->value] = ['type' => ResourceType::File, 'content' => $body, 'created' => $existing['created'] ?? $now, 'modified' => $now];

        return UploadStatus::Stored;
    }

    public function download(string|Path $path): StreamInterface
    {
        $path = $this->path($path);
        $node = $this->node($path, 'GET /v1/disk/resources/download');
        if ($node['type'] === ResourceType::Folder) {
            throw new LogicException('InMemoryDisk cannot download a folder: the real Disk would send a zip archive.');
        }

        return $this->streams->createStream($node['content']);
    }

    public function downloadTo(string|Path $path, mixed $target): int
    {
        if (\is_string($target) && ($target === '' || str_contains($target, "\0"))) {
            throw new InvalidValue('Invalid download target: the file name is empty or contains a NUL byte.');
        }

        if (!\is_string($target) && (!\is_resource($target) || get_resource_type($target) !== 'stream')) {
            throw new InvalidValue(\sprintf('Invalid download target: expected a file name or a writable stream, got %s.', get_debug_type($target)));
        }

        $content = (string) $this->download($path);
        $written = \is_string($target) ? @file_put_contents($target, $content) : @fwrite($target, $content);
        if ($written === false || $written !== \strlen($content)) {
            throw new RuntimeException('Cannot write the download to the target.');
        }

        return $written;
    }

    private function duplicate(Path $from, Path $to, bool $overwrite, string $operation): void
    {
        $this->node($from, $operation);
        if ($to->equals($from) || $to->isInside($from)) {
            throw new ApiError(403, 'DiskResourceCannotBeMovedIntoItselfError', 'Wrong new location for the resource.', null, [], $operation);
        }

        if (isset($this->nodes[$to->value])) {
            if (!$overwrite) {
                throw $this->conflict(self::ALREADY_EXISTS, $to, $operation);
            }

            $this->remove($to);
        }

        $this->checkFree($to, $operation);
        $copies = [];
        foreach ($this->nodes as $key => $node) {
            $source = Path::fromString($key);
            if ($source->equals($from) || $source->isInside($from)) {
                $copies[$to->value . substr($key, \strlen($from->value))] = $node;
            }
        }

        $this->nodes = [...$this->nodes, ...$copies];
    }

    private function remove(Path $path): void
    {
        foreach (array_keys($this->nodes) as $key) {
            $node = Path::fromString($key);
            if ($node->equals($path) || $node->isInside($path)) {
                unset($this->nodes[$key]);
            }
        }
    }

    /**
     * @throws Conflict when the place is taken or the parent folder is missing
     */
    private function checkFree(Path $path, string $operation): void
    {
        $existing = $this->nodes[$path->value] ?? null;
        if ($existing !== null || $path->isRoot()) {
            throw $this->conflict($existing === null || $existing['type'] === ResourceType::Folder ? self::FOLDER_EXISTS : self::ALREADY_EXISTS, $path, $operation);
        }

        $parent = $path->parent();
        if ($parent instanceof \Voyanara\YandexDisk\Disk\Domain\Path && !$parent->isRoot() && ($this->nodes[$parent->value]['type'] ?? null) !== ResourceType::Folder) {
            throw $this->conflict(self::PARENT_MISSING, $parent, $operation);
        }
    }

    /**
     * @return array{type: ResourceType, content: string, created: DateTimeImmutable, modified: DateTimeImmutable}
     *
     * @throws NotFound
     */
    private function node(Path $path, string $operation): array
    {
        if ($path->isRoot()) {
            $epoch = new DateTimeImmutable('@0');

            return ['type' => ResourceType::Folder, 'content' => '', 'created' => $epoch, 'modified' => $epoch];
        }

        return $this->nodes[$path->value]
            ?? throw new NotFound(404, self::NOT_FOUND, 'Resource not found.', null, [], $operation);
    }

    /**
     * @param array{type: ResourceType, content: string, created: DateTimeImmutable, modified: DateTimeImmutable} $node
     */
    private function resource(Path $path, array $node): DiskResource
    {
        $file = $node['type'] === ResourceType::File;
        $extension = strtolower(pathinfo($path->name(), \PATHINFO_EXTENSION));

        return new DiskResource(
            path: $path,
            type: $node['type'],
            name: $path->isRoot() ? 'disk' : $path->name(),
            created: $node['created'],
            modified: $node['modified'],
            size: $file ? \strlen($node['content']) : null,
            mimeType: $file ? self::MIME_TYPES[$extension] ?? 'application/octet-stream' : null,
            md5: $file ? md5($node['content']) : null,
            sha256: $file ? hash('sha256', $node['content']) : null,
        );
    }

    private function sortKey(DiskResource $resource, ?ResourceSort $sort): string|int
    {
        return match (ltrim($sort->value ?? 'name', '-')) {
            'path' => $resource->path->value,
            'created' => $resource->created->format('U.u'),
            'modified' => $resource->modified->format('U.u'),
            'size' => $resource->size ?? 0,
            default => $resource->name,
        };
    }

    private function conflict(string $error, Path $path, string $operation): Conflict
    {
        return new Conflict(409, $error, \sprintf('Conflict at "%s".', $path->value), null, [], $operation);
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock?->now() ?? new DateTimeImmutable();
    }

    /**
     * @throws InvalidValue
     */
    private function read(mixed $contents): string
    {
        if (\is_resource($contents) && get_resource_type($contents) === 'stream') {
            $mode = stream_get_meta_data($contents)['mode'];
            if (!str_contains($mode, 'r') && !str_contains($mode, '+')) {
                throw new InvalidValue('Invalid upload contents: the stream resource is not readable.');
            }

            return (string) stream_get_contents($contents);
        }

        if (!$contents instanceof StreamInterface) {
            throw new InvalidValue(\sprintf('Invalid upload contents: expected a PSR-7 stream or a readable stream resource, got %s.', get_debug_type($contents)));
        }

        $body = '';
        while (!$contents->eof()) {
            $chunk = $contents->read(self::CHUNK);
            if ($chunk === '') {
                break;
            }

            $body .= $chunk;
        }

        return $body;
    }

    private function path(string|Path $path): Path
    {
        return $path instanceof Path ? $path : Path::fromString($path);
    }
}
