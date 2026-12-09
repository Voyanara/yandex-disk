<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Infrastructure;

use Voyanara\YandexDisk\Disk\Domain\DiskInfo;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;

/**
 * GET /v1/disk (https://yandex.ru/dev/disk-api/doc/ru/reference/capacity; fields:
 * https://yandex.ru/dev/disk-api/doc/ru/reference/response-objects).
 *
 * total_space and used_space are required; every other field is optional, and an unusual value of an optional field
 * (a negative "no limit", a string) reads as null instead of breaking the answer.
 *
 * @internal
 */
final readonly class HttpDiskInfo
{
    private const string PATH = '/v1/disk';
    private const string OPERATION = 'GET ' . self::PATH;
    private const array KNOWN = ['total_space', 'used_space', 'trash_size', 'max_file_size', 'paid_max_file_size', 'is_paid', 'system_folders'];

    public function __construct(private ApiClient $api) {}

    /**
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function fetch(): DiskInfo
    {
        $data = $this->api->getJson(self::PATH);

        return new DiskInfo(
            totalSpace: $this->size($data, 'total_space'),
            usedSpace: $this->size($data, 'used_space'),
            trashSize: $this->optionalSize($data['trash_size'] ?? null),
            maxFileSize: $this->optionalSize($data['max_file_size'] ?? null),
            paidMaxFileSize: $this->optionalSize($data['paid_max_file_size'] ?? null),
            isPaid: \is_bool($data['is_paid'] ?? null) ? $data['is_paid'] : null,
            systemFolders: $this->systemFolders($data['system_folders'] ?? null),
            extra: array_diff_key($data, array_flip(self::KNOWN)),
        );
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws UnexpectedResponse
     */
    private function size(array $data, string $field): int
    {
        if (!\array_key_exists($field, $data)) {
            throw UnexpectedResponse::missingField(self::OPERATION, $field);
        }

        $value = $data[$field];
        if (!\is_int($value) || $value < 0) {
            throw UnexpectedResponse::unknownValue(self::OPERATION, $field, \is_scalar($value) ? (string) $value : get_debug_type($value));
        }

        return $value;
    }

    private function optionalSize(mixed $value): ?int
    {
        return \is_int($value) && $value >= 0 ? $value : null;
    }

    /**
     * @return array<string, string>
     */
    private function systemFolders(mixed $folders): array
    {
        if (!\is_array($folders)) {
            return [];
        }

        $result = [];
        foreach ($folders as $purpose => $path) {
            if (\is_string($purpose) && \is_string($path)) {
                $result[$purpose] = $path;
            }
        }

        return $result;
    }
}
