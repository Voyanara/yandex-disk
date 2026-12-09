<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Infrastructure;

use Generator;
use Voyanara\YandexDisk\Disk\Application\Trash;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Disk\Domain\TrashedResource;
use Voyanara\YandexDisk\Disk\Domain\TrashPath;
use Voyanara\YandexDisk\Disk\Domain\TrashSort;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\JsonFields;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\Pages;

/**
 * /v1/disk/trash/resources (docs-official/spec/20-publish-public-trash.md, "Корзина"). The Polygon run of 08.12.2026
 * showed that "trash:/" paths are accepted, restoring a folder answers 202 and only "deleted"/"created" sort.
 *
 * @internal
 */
final readonly class HttpTrash implements Trash
{
    private const string PATH = '/v1/disk/trash/resources';
    private const string GET = 'GET ' . self::PATH;
    private const array FIELDS = ['path', 'type', 'name', 'origin_path', 'deleted', 'created', 'modified', 'size', 'mime_type', 'md5'];

    public function __construct(
        private ApiClient $api,
        private HttpOperations $operations,
    ) {}

    public function list(string|TrashPath $folder = 'trash:/', ?TrashSort $sort = null, int $pageSize = 100): iterable
    {
        Pages::checkSize($pageSize);

        return $this->items($this->path($folder), $sort, $pageSize);
    }

    public function restore(string|TrashPath $path, ?string $name = null, bool $overwrite = false): void
    {
        $path = $this->item($path, 'restore');
        if ($name !== null && ($name === '' || str_contains($name, '/') || Path::fromString('/' . $name)->name() !== $name)) {
            throw new InvalidValue('Invalid name to restore under: expected one name without "/".');
        }

        $answer = $this->api->send('PUT', self::PATH . '/restore', ['path' => $path->value, 'name' => $name, 'overwrite' => $overwrite]);
        $this->operations->settle($answer, 'PUT ' . self::PATH . '/restore');
    }

    public function delete(string|TrashPath $path): void
    {
        $answer = $this->api->send('DELETE', self::PATH, ['path' => $this->item($path, 'delete')->value]);
        $this->operations->settle($answer, 'DELETE ' . self::PATH);
    }

    public function clear(): void
    {
        $this->operations->settle($this->api->send('DELETE', self::PATH), 'DELETE ' . self::PATH);
    }

    /**
     * @return Generator<int, TrashedResource>
     */
    private function items(TrashPath $folder, ?TrashSort $sort, int $pageSize): Generator
    {
        $fields = implode(',', ['_embedded.total', ...array_map(static fn(string $field): string => '_embedded.items.' . $field, self::FIELDS)]);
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
            yield $this->resource($item);
        }
    }

    /**
     * @throws UnexpectedResponse
     */
    private function resource(mixed $data): TrashedResource
    {
        if (!\is_array($data)) {
            throw UnexpectedResponse::unknownValue(self::GET, 'items', get_debug_type($data));
        }

        $path = JsonFields::text($data, 'path', self::GET);
        $type = JsonFields::text($data, 'type', self::GET);

        try {
            return new TrashedResource(
                path: TrashPath::fromString($path),
                type: ResourceType::tryFrom($type) ?? throw UnexpectedResponse::unknownValue(self::GET, 'type', $type),
                name: JsonFields::text($data, 'name', self::GET),
                originPath: JsonFields::optionalText($data['origin_path'] ?? null),
                deleted: JsonFields::optionalTime($data['deleted'] ?? null),
                created: JsonFields::optionalTime($data['created'] ?? null),
                modified: JsonFields::optionalTime($data['modified'] ?? null),
                size: JsonFields::size($data['size'] ?? null, self::GET),
                mimeType: JsonFields::optionalText($data['mime_type'] ?? null),
                md5: JsonFields::optionalText($data['md5'] ?? null),
            );
        } catch (InvalidValue) {
            throw UnexpectedResponse::unknownValue(self::GET, 'path', $path);
        }
    }

    /**
     * @throws InvalidValue for the root of the Trash
     */
    private function item(string|TrashPath $path, string $action): TrashPath
    {
        $path = $this->path($path);
        if ($path->isRoot()) {
            throw new InvalidValue(\sprintf('Refusing to %s the root of the Trash: name one item%s.', $action, $action === 'delete' ? ', or call clear()' : ''));
        }

        return $path;
    }

    private function path(string|TrashPath $path): TrashPath
    {
        return $path instanceof TrashPath ? $path : TrashPath::fromString($path);
    }
}
