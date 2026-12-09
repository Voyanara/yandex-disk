<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Infrastructure;

use Closure;
use Generator;
use Psr\Http\Message\StreamInterface;
use Voyanara\YandexDisk\Disk\Domain\MediaType;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceSort;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Publication\Application\PublicResources;
use Voyanara\YandexDisk\Publication\Domain\PublicKey;
use Voyanara\YandexDisk\Publication\Domain\PublicResource;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiAnswer;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\DownloadSink;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\JsonFields;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\Pages;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\TransferClient;

/**
 * /v1/disk/public/resources (https://yandex.ru/dev/disk-api/doc/ru/reference/public). Works without the token (a test
 * run against the live API, 08.12.2026: meta, download link and the file itself answered without it).
 *
 * The key travels inside the SDK only as a PublicKey (masked in dumps and traces) and becomes a string only in the
 * query of a request.
 *
 * @internal
 */
final readonly class HttpPublicResources implements PublicResources
{
    private const string PATH = '/v1/disk/public/resources';
    private const string GET = 'GET ' . self::PATH;
    private const string SAVE = self::PATH . '/save-to-disk';
    private const array FIELDS = ['path', 'type', 'name', 'created', 'modified', 'size', 'mime_type', 'media_type', 'md5', 'sha256'];

    /**
     * @param Closure(ApiAnswer, string): void $settle waits for the operation of a 202 answer; given by YandexDisk, so
     *                                                this module does not depend on the Disk module
     */
    public function __construct(
        private ApiClient $api,
        private TransferClient $transfers,
        private Closure $settle,
    ) {}

    public function saveToDisk(#[\SensitiveParameter] string|PublicKey $key, ?string $path = null, ?string $name = null, string|Path|null $folder = null): void
    {
        $query = [
            ...$this->query($this->key($key), $this->inner($path)),
            'name' => $name === null ? null : $this->name($name),
            'save_path' => $folder === null ? null : RealPath::of($this->api, $this->folder($folder)),
        ];
        $answer = $this->api->send('POST', self::SAVE, $query);
        ($this->settle)($answer, 'POST ' . self::SAVE);
    }

    public function get(#[\SensitiveParameter] string|PublicKey $key, ?string $path = null): PublicResource
    {
        $key = $this->key($key);
        $data = $this->api->getJson(self::PATH, [...$this->query($key, $this->inner($path)), 'fields' => implode(',', self::FIELDS)]);

        return $this->resource($data);
    }

    public function list(#[\SensitiveParameter] string|PublicKey $key, ?string $path = null, ?ResourceSort $sort = null, int $pageSize = 100): iterable
    {
        Pages::checkSize($pageSize);

        return $this->items($this->key($key), $this->inner($path), $sort, $pageSize);
    }

    public function download(#[\SensitiveParameter] string|PublicKey $key, ?string $path = null): StreamInterface
    {
        $key = $this->key($key);
        $inner = $this->inner($path);
        $operation = 'GET ' . self::PATH . '/download';

        return $this->transfers->download(fn(): string => TransferClient::href(
            $this->api->getJson(self::PATH . '/download', $this->query($key, $inner)),
            $operation,
        ));
    }

    public function downloadTo(#[\SensitiveParameter] string|PublicKey $key, ?string $path, mixed $target): int
    {
        $key = $this->key($key);
        $inner = $this->inner($path);

        return DownloadSink::write(fn(): StreamInterface => $this->download($key, $inner), $target);
    }

    /**
     * @return Generator<int, PublicResource>
     */
    private function items(PublicKey $key, ?string $path, ?ResourceSort $sort, int $pageSize): Generator
    {
        $fields = Pages::embeddedFields(self::FIELDS);
        $page = fn(int $offset, int $limit): ?array => Pages::embedded($this->api->getJson(self::PATH, [
            ...$this->query($key, $path),
            'limit' => $limit,
            'offset' => $offset,
            'sort' => $sort?->value,
            'fields' => $fields,
        ]));

        foreach (Pages::items($page, $pageSize, self::GET) as $item) {
            yield $this->resource($item);
        }
    }

    /**
     * @return array{public_key: string, path: string|null}
     */
    private function query(PublicKey $key, ?string $path): array
    {
        return ['public_key' => $key->value(), 'path' => $path];
    }

    /**
     * @throws InvalidValue
     */
    private function key(#[\SensitiveParameter] string|PublicKey $key): PublicKey
    {
        return $key instanceof PublicKey ? $key : PublicKey::fromString($key);
    }

    /**
     * A file name: one segment of a Disk path.
     *
     * @throws InvalidValue
     */
    private function name(string $name): string
    {
        if ($name === '' || str_contains($name, '/') || Path::fromString('disk:/' . $name)->name() !== $name) {
            throw new InvalidValue('Invalid name: expected one file name without "/".');
        }

        return $name;
    }

    /**
     * @throws InvalidValue
     */
    private function folder(string|Path $folder): Path
    {
        return $folder instanceof Path ? $folder : Path::fromString($folder);
    }

    /**
     * A path inside a published folder: "/bar/photo.png", checked like a Disk path.
     *
     * @throws InvalidValue
     */
    private function inner(?string $path): ?string
    {
        return $path === null ? null : Path::fromString('/' . ltrim($path, '/'))->relative();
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
