<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Infrastructure;

use Voyanara\YandexDisk\Disk\Domain\DiskResource;
use Voyanara\YandexDisk\Disk\Domain\MediaType;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\JsonFields;

/**
 * Object Resource of the API (https://yandex.ru/dev/disk-api/doc/ru/reference/response-objects) to {@see DiskResource}.
 *
 * Required: path, type, name, created, modified (Swagger "required"). An unusual value of an optional field reads
 * as null instead of breaking the answer.
 *
 * @internal
 */
final readonly class ResourceMapper
{
    /** Fields the SDK reads; sent as "fields" so the API leaves out previews and download links. */
    public const array FIELDS = [
        'name', 'path', 'type', 'created', 'modified', 'size', 'mime_type', 'media_type', 'md5', 'sha256',
        'public_key', 'custom_properties', 'resource_id', 'revision',
    ];

    /**
     * @throws UnexpectedResponse
     */
    public function resource(mixed $data, string $operation): DiskResource
    {
        if (!\is_array($data)) {
            throw UnexpectedResponse::unknownValue($operation, 'items', get_debug_type($data));
        }

        $path = JsonFields::text($data, 'path', $operation);
        $type = JsonFields::text($data, 'type', $operation);

        try {
            return new DiskResource(
                path: Path::fromString($path),
                type: ResourceType::tryFrom($type) ?? throw UnexpectedResponse::unknownValue($operation, 'type', $type),
                name: JsonFields::text($data, 'name', $operation),
                created: JsonFields::time($data, 'created', $operation),
                modified: JsonFields::time($data, 'modified', $operation),
                size: JsonFields::size($data['size'] ?? null, $operation),
                mimeType: JsonFields::optionalText($data['mime_type'] ?? null),
                mediaType: \is_string($data['media_type'] ?? null) ? MediaType::fromApi($data['media_type']) : null,
                md5: JsonFields::optionalText($data['md5'] ?? null),
                sha256: JsonFields::optionalText($data['sha256'] ?? null),
                isPublished: JsonFields::optionalText($data['public_key'] ?? null) !== null,
                customProperties: JsonFields::properties($data['custom_properties'] ?? null),
                resourceId: JsonFields::optionalText($data['resource_id'] ?? null),
                revision: JsonFields::optionalInt($data['revision'] ?? null),
            );
        } catch (InvalidValue) {
            throw UnexpectedResponse::unknownValue($operation, 'path', $path);
        }
    }
}
