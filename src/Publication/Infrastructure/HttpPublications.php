<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Infrastructure;

use Generator;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Publication\Application\Publications;
use Voyanara\YandexDisk\Publication\Domain\PublicKey;
use Voyanara\YandexDisk\Publication\Domain\PublishedResource;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\JsonFields;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\Pages;

/**
 * publish, unpublish and the list of published resources (https://yandex.ru/dev/disk-api/doc/ru/reference/publish).
 * Publishing without a body works (a test run against the live API, 08.12.2026) and answers only a Link: the key and
 * the link are read with a second request.
 *
 * @internal
 */
final readonly class HttpPublications implements Publications
{
    private const string RESOURCES = '/v1/disk/resources';
    private const string LIST = '/v1/disk/resources/public';
    private const array FIELDS = ['path', 'type', 'name', 'public_key', 'public_url', 'modified', 'size'];

    public function __construct(private ApiClient $api) {}

    public function publish(string|Path $path): PublishedResource
    {
        $path = $this->path($path);
        $this->api->send('PUT', self::RESOURCES . '/publish', ['path' => $path->value]);

        $data = $this->api->getJson(self::RESOURCES, ['path' => $path->value, 'fields' => implode(',', self::FIELDS)]);

        return $this->resource($data, 'GET ' . self::RESOURCES);
    }

    public function unpublish(string|Path $path): void
    {
        $this->api->send('PUT', self::RESOURCES . '/unpublish', ['path' => $this->path($path)->value]);
    }

    public function list(?ResourceType $type = null, int $pageSize = 100): iterable
    {
        Pages::checkSize($pageSize);

        return $this->items($type, $pageSize);
    }

    /**
     * @return Generator<int, PublishedResource>
     */
    private function items(?ResourceType $type, int $pageSize): Generator
    {
        // The list has no "total": the echoed limit and offset tell a capped page from the last one.
        $fields = implode(',', ['limit', 'offset', ...array_map(static fn(string $field): string => 'items.' . $field, self::FIELDS)]);
        $page = fn(int $offset, int $limit): array => Pages::page(
            $this->api->getJson(self::LIST, ['limit' => $limit, 'offset' => $offset, 'type' => $type?->value, 'fields' => $fields]),
        );

        foreach (Pages::items($page, $pageSize, 'GET ' . self::LIST) as $item) {
            yield $this->resource($item, 'GET ' . self::LIST);
        }
    }

    /**
     * @throws UnexpectedResponse
     */
    private function resource(#[\SensitiveParameter] mixed $data, string $operation): PublishedResource
    {
        if (!\is_array($data)) {
            throw UnexpectedResponse::unknownValue($operation, 'items', get_debug_type($data));
        }

        $path = JsonFields::text($data, 'path', $operation);
        $type = JsonFields::text($data, 'type', $operation);
        $key = JsonFields::text($data, 'public_key', $operation);
        $url = JsonFields::optionalText($data['public_url'] ?? null);

        try {
            $publicKey = PublicKey::fromString($key);
            $publicUrl = $url === null ? null : PublicKey::fromString($url);
        } catch (InvalidValue) {
            throw UnexpectedResponse::unknownValue($operation, 'public_key', '(hidden)');
        }

        try {
            return new PublishedResource(
                path: Path::fromString($path),
                type: ResourceType::tryFrom($type) ?? throw UnexpectedResponse::unknownValue($operation, 'type', $type),
                name: JsonFields::text($data, 'name', $operation),
                publicKey: $publicKey,
                publicUrl: $publicUrl,
                modified: JsonFields::optionalTime($data['modified'] ?? null),
                size: JsonFields::size($data['size'] ?? null, $operation),
            );
        } catch (InvalidValue) {
            throw UnexpectedResponse::unknownValue($operation, 'path', $path);
        }
    }

    private function path(string|Path $path): Path
    {
        return $path instanceof Path ? $path : Path::fromString($path);
    }
}
