<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Application;

use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Voyanara\YandexDisk\Disk\Domain\ResourceSort;
use Voyanara\YandexDisk\Publication\Domain\PublicKey;
use Voyanara\YandexDisk\Publication\Domain\PublicResource;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Resources other people published, by public key or link ("https://yadi.sk/d/…"). No token is needed:
 * YandexDisk::anonymous() gives this without one. $path addresses a resource inside a published folder.
 *
 * @see https://yandex.ru/dev/disk-api/doc/ru/reference/public
 */
interface PublicResources
{
    /**
     * @throws InvalidValue for a malformed key or path
     * @throws NotFound     for an unknown key, or when the owner forbade downloading
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function get(string|PublicKey $key, ?string $path = null): PublicResource;

    /**
     * Contents of a published folder, read lazily page by page; folders first.
     *
     * @return iterable<int, PublicResource>
     *
     * @throws InvalidValue for a malformed key, path or page size (at once)
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse while iterating
     */
    public function list(string|PublicKey $key, ?string $path = null, ?ResourceSort $sort = null, int $pageSize = 100): iterable;

    /**
     * @throws InvalidValue for a malformed key or path
     * @throws NotFound
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function download(string|PublicKey $key, ?string $path = null): StreamInterface;

    /**
     * Downloads into a local file or a writable resource. A local file replaces the target only when complete.
     *
     * @param resource|string $target
     *
     * @return int bytes written
     *
     * @throws InvalidValue     for a malformed key, path or target
     * @throws RuntimeException when the local file cannot be opened or written
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function downloadTo(string|PublicKey $key, ?string $path, mixed $target): int;
}
