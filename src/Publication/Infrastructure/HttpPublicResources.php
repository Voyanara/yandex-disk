<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Infrastructure;

use Generator;
use Psr\Http\Message\StreamInterface;
use Voyanara\YandexDisk\Disk\Domain\MediaType;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceSort;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Disk\Domain\TransferUrl;
use Voyanara\YandexDisk\Publication\Application\PublicResources;
use Voyanara\YandexDisk\Publication\Domain\PublicKey;
use Voyanara\YandexDisk\Publication\Domain\PublicResource;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\DownloadSink;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\JsonFields;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\Pages;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\TransferClient;

/**
 * /v1/disk/public/resources (docs-official/spec/20-publish-public-trash.md, "Чужие публичные ресурсы"). Works
 * without the token (Polygon 08.12.2026: meta, download link and the file itself answered without it).
 *
 * @internal
 */
final readonly class HttpPublicResources implements PublicResources
{
    private const string PATH = '/v1/disk/public/resources';
    private const string GET = 'GET ' . self::PATH;
    private const array FIELDS = ['path', 'type', 'name', 'created', 'modified', 'size', 'mime_type', 'media_type', 'md5', 'sha256'];

    public function __construct(
        private ApiClient $api,
        private TransferClient $transfers,
    ) {}

    public function get(string|PublicKey $key, ?string $path = null): PublicResource
    {
        $data = $this->api->getJson(self::PATH, [...$this->address($key, $path), 'fields' => implode(',', self::FIELDS)]);

        return $this->resource($data);
    }

    public function list(string|PublicKey $key, ?string $path = null, ?ResourceSort $sort = null, int $pageSize = 100): iterable
    {
        Pages::checkSize($pageSize);

        return $this->items($this->address($key, $path), $sort, $pageSize);
    }

    public function download(string|PublicKey $key, ?string $path = null): StreamInterface
    {
        $address = $this->address($key, $path);

        return $this->transfers->download(function () use ($address): string {
            $operation = 'GET ' . self::PATH . '/download';
            $href = $this->api->getJson(self::PATH . '/download', $address)['href'] ?? null;
            if (!\is_string($href)) {
                throw UnexpectedResponse::missingField($operation, 'href');
            }

            try {
                return TransferUrl::fromString($href)->value();
            } catch (InvalidValue) {
                throw UnexpectedResponse::foreignTransferLink($operation);
            }
        });
    }

    public function downloadTo(string|PublicKey $key, ?string $path, mixed $target): int
    {
        $this->address($key, $path);

        return DownloadSink::write(fn(): StreamInterface => $this->download($key, $path), $target);
    }

    /**
     * @param array{public_key: string, path?: string} $address
     *
     * @return Generator<int, PublicResource>
     */
    private function items(array $address, ?ResourceSort $sort, int $pageSize): Generator
    {
        $fields = implode(',', ['_embedded.total', ...array_map(static fn(string $field): string => '_embedded.items.' . $field, self::FIELDS)]);
        $page = function (int $offset, int $limit) use ($address, $sort, $fields): ?array {
            $data = $this->api->getJson(self::PATH, [...$address, 'limit' => $limit, 'offset' => $offset, 'sort' => $sort?->value, 'fields' => $fields]);
            $embedded = $data['_embedded'] ?? null;

            return \is_array($embedded) ? [$embedded['items'] ?? [], $embedded['total'] ?? null] : null;
        };

        foreach (Pages::items($page, $pageSize, self::GET) as $item) {
            yield $this->resource($item);
        }
    }

    /**
     * @return array{public_key: string, path?: string}
     *
     * @throws InvalidValue
     */
    private function address(#[\SensitiveParameter] string|PublicKey $key, ?string $path): array
    {
        $address = ['public_key' => ($key instanceof PublicKey ? $key : PublicKey::fromString($key))->value()];
        if ($path !== null) {
            $address['path'] = Path::fromString('/' . ltrim($path, '/'))->relative();
        }

        return $address;
    }

    /**
     * @throws UnexpectedResponse
     */
    private function resource(mixed $data): PublicResource
    {
        if (!\is_array($data)) {
            throw UnexpectedResponse::unknownValue(self::GET, 'items', get_debug_type($data));
        }

        $path = JsonFields::text($data, 'path', self::GET);
        $type = JsonFields::text($data, 'type', self::GET);

        try {
            return new PublicResource(
                path: $path,
                type: ResourceType::tryFrom($type) ?? throw UnexpectedResponse::unknownValue(self::GET, 'type', $type),
                name: JsonFields::text($data, 'name', self::GET),
                created: JsonFields::optionalTime($data['created'] ?? null),
                modified: JsonFields::optionalTime($data['modified'] ?? null),
                size: JsonFields::size($data['size'] ?? null, self::GET),
                mimeType: JsonFields::optionalText($data['mime_type'] ?? null),
                mediaType: \is_string($data['media_type'] ?? null) ? MediaType::fromApi($data['media_type']) : null,
                md5: JsonFields::optionalText($data['md5'] ?? null),
                sha256: JsonFields::optionalText($data['sha256'] ?? null),
            );
        } catch (InvalidValue) {
            throw UnexpectedResponse::unknownValue(self::GET, 'path', $path);
        }
    }
}
