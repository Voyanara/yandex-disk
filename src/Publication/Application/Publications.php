<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Application;

use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Publication\Domain\AvailablePublicSettings;
use Voyanara\YandexDisk\Publication\Domain\PublicAccess;
use Voyanara\YandexDisk\Publication\Domain\PublicSettings;
use Voyanara\YandexDisk\Publication\Domain\PublishedResource;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Public links to your own resources. Only the owner may publish and unpublish.
 *
 * @see https://yandex.ru/dev/disk-api/doc/ru/reference/publish
 */
interface Publications
{
    /**
     * Opens access by link (for anyone who has it) and returns the key and the link. It takes two requests: when the
     * second one (reading the link) fails, the resource is already public; call publish() again to read the link.
     *
     * @throws InvalidValue for a malformed path
     * @throws NotFound
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function publish(string|Path $path): PublishedResource;

    /**
     * Closes public and personal access; old links stop working.
     *
     * @throws InvalidValue for a malformed path
     * @throws NotFound
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function unpublish(string|Path $path): void;

    /**
     * Your published resources, latest first, read lazily page by page.
     *
     * @param ResourceType|null $type only files or only folders
     *
     * @return iterable<int, PublishedResource>
     *
     * @throws InvalidValue for a malformed page size (at once)
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse while iterating
     */
    public function list(?ResourceType $type = null, int $pageSize = 100): iterable;

    /**
     * Access settings of a published resource: link lifetime, who has access and whether a password is set. For an
     * "app:/..." path it takes one more request: these methods of the API need the real "disk:/Приложения/..." path.
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/public-settings-get
     *
     * @throws InvalidValue for a malformed path
     * @throws NotFound
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function settings(string|Path $path): PublicSettings;

    /**
     * Changes access settings of a published resource; what is null stays as it is. The API documents it for Yandex 360
     * organisations: on a personal Disk it answered 400 (with accesses) and 404 (with a lifetime) in a test run
     * against the live API on 09.12.2026, so it is not checked on a real Disk. The API documents no way to remove
     * a lifetime once set: unpublish and publish again for a link without one.
     *
     * The documentation leaves open whether $accesses replace the list or add to it, and whether $availableUntil is a
     * lifetime in seconds (as its table says) or a Unix time (as its example looks). The SDK sends both as given.
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/public-settings-change
     *
     * @param int|null                $availableUntil link lifetime, see above; 0 or more
     * @param string|null             $password       needed for PublicRight::ReadWithPassword and
     *                                                ReadWithPasswordWithoutDownload
     * @param list<PublicAccess>|null $accesses       built with PublicAccess::everyone(), employees(), user(), group(),
     *                                                department()
     *
     * @throws InvalidValue for a malformed path, nothing to change, a negative lifetime, an empty password,
     *                      something that is not a PublicAccess, or a password right without a password
     * @throws NotFound
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function changeSettings(
        string|Path $path,
        ?int $availableUntil = null,
        #[\SensitiveParameter]
        ?string $password = null,
        ?array $accesses = null,
    ): void;

    /**
     * Which access settings the owner of the token may give to the resource.
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/public-settings-get-available
     *
     * @throws InvalidValue for a malformed path
     * @throws NotFound
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function availableSettings(string|Path $path): AvailablePublicSettings;
}
