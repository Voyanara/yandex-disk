<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Flysystem;

use Psr\Http\Message\StreamInterface;
use Throwable;
use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Disk\Domain\DiskResource;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceSort;
use Voyanara\YandexDisk\Disk\Domain\UploadStatus;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Testing\InMemoryDisk;

/**
 * InMemoryDisk with what it does not do and the real Disk does, switched on per test: accepted (202) uploads that
 * appear a little later, failures, answers without some fields, download streams that cannot be detached.
 * Records every call as "method path [details]".
 */
final class ScriptedDisk implements Resources, Transfers
{
    public readonly InMemoryDisk $memory;

    /** @var list<string> */
    public array $calls = [];

    /** Thrown by every call, when set. */
    public ?Throwable $failure = null;

    /** @var array<string, list<Throwable>> thrown by the next calls of a method, one per call */
    public array $failures = [];

    /** Runs inside delete() before the deletion: a change made by someone else meanwhile. */
    public ?\Closure $beforeDelete = null;

    /** Uploads answer 202 instead of 201. */
    public bool $acceptUploads = false;

    /** After an accepted upload, get() of that file answers 404 this many times. */
    public int $hiddenFor = 0;

    /** @var array<string, DiskResource> answers of get() by path, instead of the stored resource */
    public array $answers = [];

    /** Returned by download() instead of the stored contents, when set. */
    public ?StreamInterface $download = null;

    /** Thrown by a listing after its first item, like a folder that disappears between two pages. */
    public ?Throwable $lateListFailure = null;

    public function __construct()
    {
        $this->memory = new InMemoryDisk();
    }

    public function get(string|Path $path): DiskResource
    {
        $this->call('get', $path);
        if ($this->hiddenFor > 0) {
            --$this->hiddenFor;

            throw new NotFound(404, 'DiskNotFoundError', 'Resource not found.', null, [], 'GET /v1/disk/resources');
        }

        return $this->answers[$this->value($path)] ?? $this->memory->get($path);
    }

    public function list(string|Path $folder, ?ResourceSort $sort = null, int $pageSize = 100): iterable
    {
        $this->call('list', $folder);
        $items = $this->memory->list($folder, $sort, $pageSize);
        $failure = $this->lateListFailure;

        return $failure instanceof Throwable ? (static function () use ($items, $failure): \Generator {
            foreach ($items as $item) {
                yield $item;

                throw $failure;
            }
        })() : $items;
    }

    public function exists(string|Path $path): bool
    {
        $this->call('exists', $path);

        return $this->memory->exists($path);
    }

    public function createFolder(string|Path $path, bool $recursive = false): void
    {
        $this->call('createFolder', $path, $recursive ? 'recursive' : '');
        $this->memory->createFolder($path, $recursive);
    }

    public function copy(string|Path $from, string|Path $to, bool $overwrite = false): void
    {
        $this->call('copy', $from, $this->value($to) . ($overwrite ? ' overwrite' : ''));
        $this->memory->copy($from, $to, $overwrite);
    }

    public function move(string|Path $from, string|Path $to, bool $overwrite = false): void
    {
        $this->call('move', $from, $this->value($to) . ($overwrite ? ' overwrite' : ''));
        $this->memory->move($from, $to, $overwrite);
    }

    public function delete(string|Path $path, bool $permanently = false, ?string $md5 = null): void
    {
        $this->call('delete', $path, ($permanently ? 'permanently' : 'to the Trash') . ($md5 === null ? '' : ' md5'));
        if ($this->beforeDelete instanceof \Closure) {
            ($this->beforeDelete)();
        }

        $this->memory->delete($path, $permanently, $md5);
    }

    public function upload(string|Path $path, mixed $contents, bool $overwrite = false): UploadStatus
    {
        $this->call('upload', $path, $overwrite ? 'overwrite' : '');
        $this->memory->upload($path, $contents, $overwrite);

        return $this->acceptUploads ? UploadStatus::Accepted : UploadStatus::Stored;
    }

    public function download(string|Path $path): StreamInterface
    {
        $this->call('download', $path);

        return $this->download ?? $this->memory->download($path);
    }

    public function downloadTo(string|Path $path, mixed $target): int
    {
        $this->call('downloadTo', $path);

        return $this->memory->downloadTo($path, $target);
    }

    public function setCustomProperties(string|Path $path, array $properties): DiskResource
    {
        $this->call('setCustomProperties', $path);

        return $this->memory->setCustomProperties($path, $properties);
    }

    public function files(array $mediaTypes = [], int $pageSize = 100): iterable
    {
        $this->call('files', '/');

        return $this->memory->files($mediaTypes, $pageSize);
    }

    public function lastUploaded(int $limit = 20, array $mediaTypes = []): array
    {
        $this->call('lastUploaded', '/');

        return $this->memory->lastUploaded($limit, $mediaTypes);
    }

    public function uploadFromUrl(string|Path $path, #[\SensitiveParameter] string $url, bool $followRedirects = true): void
    {
        $this->call('uploadFromUrl', $path);
        $this->memory->uploadFromUrl($path, $url, $followRedirects);
    }

    private function call(string $method, string|Path $path, string $details = ''): void
    {
        $this->calls[] = rtrim($method . ' ' . $this->value($path) . ' ' . $details);
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        if (($this->failures[$method] ?? []) !== []) {
            throw array_shift($this->failures[$method]);
        }
    }

    private function value(string|Path $path): string
    {
        return $path instanceof Path ? $path->value : $path;
    }
}
