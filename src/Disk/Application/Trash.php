<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Application;

use Voyanara\YandexDisk\Disk\Domain\TrashedResource;
use Voyanara\YandexDisk\Disk\Domain\TrashPath;
use Voyanara\YandexDisk\Disk\Domain\TrashSort;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationTimedOut;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * The Trash of the Disk. Paths are the ones the listing returns ("trash:/name_<hash>"). Moving to the Trash does not
 * free space; deleting from it does.
 *
 * @see https://yandex.ru/dev/disk-api/doc/ru/reference/trash-delete
 */
interface Trash
{
    /**
     * Contents of the Trash (or of a folder in it), read lazily page by page.
     *
     * @return iterable<int, TrashedResource>
     *
     * @throws InvalidValue for a malformed path or page size (at once)
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse while iterating
     */
    public function list(string|TrashPath $folder = 'trash:/', ?TrashSort $sort = null, int $pageSize = 100): iterable;

    /**
     * Restores a resource to where it was; missing parent folders are created. $name restores it under another name.
     * Without $overwrite an existing resource at the target is a Conflict.
     *
     * @throws InvalidValue for a malformed path or name, or the root of the Trash
     * @throws NotFound|Conflict
     * @throws OperationFailed|OperationTimedOut
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function restore(string|TrashPath $path, ?string $name = null, bool $overwrite = false): void;

    /**
     * Deletes one resource from the Trash for good. The root is refused: use clear().
     *
     * @throws InvalidValue for a malformed path or the root of the Trash
     * @throws NotFound
     * @throws OperationFailed|OperationTimedOut
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function delete(string|TrashPath $path): void;

    /**
     * Empties the whole Trash for good.
     *
     * @throws OperationFailed|OperationTimedOut
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function clear(): void;
}
