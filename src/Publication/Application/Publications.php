<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Application;

use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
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
}
