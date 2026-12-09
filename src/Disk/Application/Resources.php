<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Application;

use Voyanara\YandexDisk\Disk\Domain\DiskResource;
use Voyanara\YandexDisk\Disk\Domain\MediaType;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceSort;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationTimedOut;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Files and folders of the Disk. Paths are "disk:/…", "app:/…" or "/…" (the same as "disk:/…"), or a {@see Path}.
 *
 * Copying, moving and deleting folders run on the server as asynchronous operations; these methods wait for them
 * to end (up to the operation timeout of the SDK, 10 minutes by default).
 *
 * The interface is for using and replacing the SDK in tests (see Testing\InMemoryDisk); implementing it yourself is
 * not covered by the backward compatibility promise.
 */
interface Resources
{
    /**
     * Metadata of a file or folder (without the folder contents).
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/meta
     *
     * @throws InvalidValue for a malformed path
     * @throws NotFound     when nothing is there
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function get(string|Path $path): DiskResource;

    /**
     * Contents of a folder, read lazily page by page as the result is iterated. Folders come first and files after,
     * whatever the sort. A file or an empty folder gives nothing. Changes made while iterating may make items
     * appear twice or be skipped: the API pages by offset.
     *
     * @param int $pageSize items per request, 1 to 10000
     *
     * @return iterable<int, DiskResource>
     *
     * @throws InvalidValue for a malformed path or page size (at once, before iterating)
     * @throws NotFound     while iterating, when the folder does not exist
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse while iterating
     */
    public function list(string|Path $folder, ?ResourceSort $sort = null, int $pageSize = 100): iterable;

    /**
     * @throws InvalidValue for a malformed path
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse for anything but "not found"
     */
    public function exists(string|Path $path): bool;

    /**
     * Creates a folder. The API creates one level at a time: with $recursive the missing parents are created too
     * and an existing folder is not an error.
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/create-folder
     *
     * @throws InvalidValue for a malformed path
     * @throws Conflict     when something is already there, or the parent is missing (without $recursive)
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function createFolder(string|Path $path, bool $recursive = false): void;

    /**
     * Copies a file or folder to the full new path. Without $overwrite an existing target is a Conflict.
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/copy
     *
     * @throws InvalidValue      for a malformed path
     * @throws NotFound|Conflict
     * @throws OperationFailed   when the copying of a folder failed on the server
     * @throws OperationTimedOut when it is still running after the operation timeout
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function copy(string|Path $from, string|Path $to, bool $overwrite = false): void;

    /**
     * Moves or renames a file or folder to the full new path. Without $overwrite an existing target is a Conflict.
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/move
     *
     * @throws InvalidValue      for a malformed path
     * @throws NotFound|Conflict
     * @throws OperationFailed|OperationTimedOut
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function move(string|Path $from, string|Path $to, bool $overwrite = false): void;

    /**
     * Deletes a file or folder. Like the API, it moves it to the Trash by default, which does not free space;
     * $permanently deletes it for good. With $md5 only a file with this checksum is deleted. A root is refused.
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/delete
     *
     * @throws InvalidValue      for a malformed path or md5, and for "/" and "app:/"
     * @throws NotFound
     * @throws OperationFailed|OperationTimedOut
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function delete(string|Path $path, bool $permanently = false, ?string $md5 = null): void;

    /**
     * Sets custom properties of a file or folder: they are added to the existing ones, a key with null is removed.
     * Values are strings, numbers or booleans; the whole JSON object of the request may take up to 1024 characters.
     * The properties come back in DiskResource::$customProperties of every listing.
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/meta-add
     *
     * @param array<array-key, string|int|float|bool|null> $properties a name made of digits may be an integer key
     *
     * @return DiskResource the resource after the change
     *
     * @throws InvalidValue for a malformed path, no properties, an empty key, a value that is not a scalar or null,
     *                      or more than 1024 characters
     * @throws NotFound
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function setCustomProperties(string|Path $path, array $properties): DiskResource;

    /**
     * Every file of the Disk (or of the application folder, for a token limited to it) as a flat list, read lazily
     * page by page. The API sorts it by name.
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/all-files
     *
     * @param list<MediaType> $mediaTypes only files of these types; empty for all
     * @param int             $pageSize   items per request, 1 to 10000
     *
     * @return iterable<int, DiskResource>
     *
     * @throws InvalidValue for MediaType::Unknown or a malformed page size (at once)
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse while iterating
     */
    public function files(array $mediaTypes = [], int $pageSize = 100): iterable;

    /**
     * The most recently uploaded files, newest first. The API has no paging here: at most $limit files.
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/recent-upload
     *
     * @param int             $limit      1 to 10000
     * @param list<MediaType> $mediaTypes only files of these types; empty for all
     *
     * @return list<DiskResource>
     *
     * @throws InvalidValue for MediaType::Unknown or a malformed limit
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function lastUploaded(int $limit = 20, array $mediaTypes = []): array;
}
