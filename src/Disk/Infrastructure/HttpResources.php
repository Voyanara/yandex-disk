<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Infrastructure;

use Generator;
use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Domain\DiskResource;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceSort;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\Pages;

/**
 * /v1/disk/resources: meta, create-folder, copy, move, delete (docs-official/spec/10-files.md).
 *
 * @internal
 */
final readonly class HttpResources implements Resources
{
    private const string PATH = '/v1/disk/resources';
    private const string GET = 'GET ' . self::PATH;
    private const string FOLDER_EXISTS = 'DiskPathPointsToExistentDirectoryError';
    private const string PARENT_MISSING = 'DiskPathDoesntExistsError';

    private ResourceMapper $mapper;

    public function __construct(
        private ApiClient $api,
        private HttpOperations $operations,
    ) {
        $this->mapper = new ResourceMapper();
    }

    public function get(string|Path $path): DiskResource
    {
        $data = $this->api->getJson(self::PATH, [
            'path' => $this->path($path)->value,
            'fields' => implode(',', ResourceMapper::FIELDS),
        ]);

        return $this->mapper->resource($data, self::GET);
    }

    public function list(string|Path $folder, ?ResourceSort $sort = null, int $pageSize = 100): iterable
    {
        Pages::checkSize($pageSize);

        return $this->pages($this->path($folder), $sort, $pageSize);
    }

    public function exists(string|Path $path): bool
    {
        try {
            $this->api->getJson(self::PATH, ['path' => $this->path($path)->value, 'fields' => 'path']);
        } catch (NotFound) {
            return false;
        }

        return true;
    }

    public function createFolder(string|Path $path, bool $recursive = false): void
    {
        $path = $this->path($path);
        if (!$recursive) {
            $this->api->send('PUT', self::PATH, ['path' => $path->value]);

            return;
        }

        $this->createWithParents($path);
    }

    public function copy(string|Path $from, string|Path $to, bool $overwrite = false): void
    {
        $this->transfer('copy', $from, $to, $overwrite);
    }

    public function move(string|Path $from, string|Path $to, bool $overwrite = false): void
    {
        $this->transfer('move', $from, $to, $overwrite);
    }

    public function delete(string|Path $path, bool $permanently = false, ?string $md5 = null): void
    {
        $path = $this->path($path);
        if ($path->isRoot()) {
            throw new InvalidValue(\sprintf('Refusing to delete the root "%s": it would delete everything in it.', $path->value));
        }

        if ($md5 !== null && preg_match('/\A[0-9a-f]{32}\z/i', $md5) !== 1) {
            throw new InvalidValue('Invalid md5: expected 32 hexadecimal characters.');
        }

        $answer = $this->api->send('DELETE', self::PATH, [
            'path' => $path->value,
            'permanently' => $permanently,
            'md5' => $md5 === null ? null : strtolower($md5),
        ]);
        $this->operations->settle($answer, 'DELETE ' . self::PATH);
    }

    /**
     * @return Generator<int, DiskResource>
     */
    private function pages(Path $folder, ?ResourceSort $sort, int $pageSize): Generator
    {
        $fields = implode(',', ['_embedded.total', ...array_map(static fn(string $field): string => '_embedded.items.' . $field, ResourceMapper::FIELDS)]);
        $page = function (int $offset, int $limit) use ($folder, $sort, $fields): ?array {
            $data = $this->api->getJson(self::PATH, [
                'path' => $folder->value,
                'limit' => $limit,
                'offset' => $offset,
                'sort' => $sort?->value,
                'fields' => $fields,
            ]);
            $embedded = $data['_embedded'] ?? null;

            return \is_array($embedded) ? [$embedded['items'] ?? [], $embedded['total'] ?? null] : null;
        };

        foreach (Pages::items($page, $pageSize, self::GET) as $item) {
            yield $this->mapper->resource($item, self::GET);
        }
    }

    private function createWithParents(Path $path): void
    {
        $parent = $path->parent();
        if (!$parent instanceof \Voyanara\YandexDisk\Disk\Domain\Path) {
            return;
        }

        try {
            $this->createExisting($path);
        } catch (Conflict $e) {
            if ($e->error !== self::PARENT_MISSING) {
                throw $e;
            }

            $this->createWithParents($parent);
            $this->createExisting($path);
        }
    }

    /**
     * Creates a folder; an existing folder is fine.
     */
    private function createExisting(Path $path): void
    {
        try {
            $this->api->send('PUT', self::PATH, ['path' => $path->value]);
        } catch (Conflict $e) {
            if ($e->error !== self::FOLDER_EXISTS) {
                throw $e;
            }
        }
    }

    /**
     * @param 'copy'|'move' $action
     */
    private function transfer(string $action, string|Path $from, string|Path $to, bool $overwrite): void
    {
        $endpoint = self::PATH . '/' . $action;
        $answer = $this->api->send('POST', $endpoint, [
            'from' => $this->path($from)->value,
            'path' => $this->path($to)->value,
            'overwrite' => $overwrite,
        ]);
        $this->operations->settle($answer, 'POST ' . $endpoint);
    }

    private function path(string|Path $path): Path
    {
        return $path instanceof Path ? $path : Path::fromString($path);
    }
}
