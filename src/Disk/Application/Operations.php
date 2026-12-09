<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Application;

use Voyanara\YandexDisk\Disk\Domain\OperationStatus;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationTimedOut;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;

/**
 * Asynchronous operations of the Disk. Methods of the SDK already wait for them; this is for an operation that
 * outlived the timeout ({@see OperationTimedOut::$operationHref}).
 *
 * @see https://yandex.ru/dev/disk-api/doc/ru/reference/operations
 */
interface Operations
{
    /**
     * @param string $href the status link of the operation, as the API gave it
     *
     * @throws UnexpectedResponse for a link outside https://cloud-api.yandex.net/v1/ or an unknown status
     * @throws ApiRequestFailed|TransportFailed
     */
    public function status(string $href): OperationStatus;

    /**
     * Waits until the operation ends: pauses grow from 0.5 to 5 seconds, the last look is at the timeout.
     *
     * @throws OperationFailed
     * @throws OperationTimedOut
     * @throws UnexpectedResponse|ApiRequestFailed|TransportFailed
     */
    public function wait(string $href): void;
}
