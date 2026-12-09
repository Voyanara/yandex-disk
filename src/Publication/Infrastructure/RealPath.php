<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Infrastructure;

use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\JsonFields;

/**
 * The real path of a resource for the methods under /v1/disk/public/resources (public-settings, save-to-disk): they
 * answer 404 for "app:/…" and need "disk:/Приложения/<app>/…" (a test run against the live API, 09.12.2026).
 * Takes one metadata request for an application path and none for a Disk path.
 *
 * @internal
 */
final readonly class RealPath
{
    private const string RESOURCES = '/v1/disk/resources';

    /**
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public static function of(ApiClient $api, Path $path): string
    {
        if (!$path->isAppFolder()) {
            return $path->value;
        }

        $data = $api->getJson(self::RESOURCES, ['path' => $path->value, 'fields' => 'path']);

        return JsonFields::text($data, 'path', 'GET ' . self::RESOURCES);
    }
}
