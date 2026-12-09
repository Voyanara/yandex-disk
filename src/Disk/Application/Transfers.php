<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Application;

use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\UploadStatus;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\InsufficientStorage;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationTimedOut;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Application\Exception\UploadLimitExceeded;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * File contents. Bodies are streamed: nothing is read into memory whole, so files of any size work (with Guzzle,
 * ext-curl is needed to stream an upload; see the README).
 *
 * The interface is for using and replacing the SDK in tests; implementing it yourself is not covered by the backward
 * compatibility promise.
 */
interface Transfers
{
    /**
     * Uploads a file. A body that can be rewound (a file, php://temp) is sent again with a fresh link after 429 or a
     * server failure; a pipe or socket is sent once, chunked. Without $overwrite an existing file is a Conflict.
     * The parent folder must exist.
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/upload
     *
     * @param StreamInterface|resource $contents sent from its current position to the end; a resource stays open and
     *                                           belongs to the caller
     *
     * @throws InvalidValue                  for a malformed path or something that is not a stream or a readable resource
     * @throws Conflict                      when the file exists and $overwrite is false, or the parent folder is missing
     * @throws UploadLimitExceeded           for a file over the limit of the account or the monthly traffic limit
     * @throws InsufficientStorage
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function upload(string|Path $path, mixed $contents, bool $overwrite = false): UploadStatus;

    /**
     * Opens a file for reading. A folder comes as a zip archive. Failures after this method returned (the connection
     * breaks while you read) come from the stream of your HTTP client and are not repeated.
     *
     * Whether the body streams depends on the HTTP client: the default Guzzle client first saves the whole file into
     * php://temp (memory up to 2 MB, then a temporary file) and returns when it is complete; symfony/http-client
     * returns at once and streams.
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/content
     *
     * @throws InvalidValue for a malformed path
     * @throws NotFound
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function download(string|Path $path): StreamInterface;

    /**
     * Downloads a file into a local file or into an open writable resource, in chunks of 64 KiB. A local file is
     * written under a temporary name next to it and replaces the target only when complete: a failure leaves an
     * existing file as it was.
     *
     * @param resource|string $target a local file name or a writable resource
     *
     * @return int bytes written
     *
     * @throws InvalidValue     for a malformed path or target
     * @throws RuntimeException when the local file cannot be opened or written
     * @throws NotFound
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function downloadTo(string|Path $path, mixed $target): int;

    /**
     * Has the Disk download a file from the internet to $path and waits until it is done (up to the operation timeout
     * of the SDK). The file never passes through your server. There is no overwrite: an existing file is a Conflict.
     * The Disk does not try again when its download fails: that is an OperationFailed.
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/upload-ext
     *
     * @param string $url             an http or https link without credentials in it; it is sent to the API, not
     *                                fetched by the SDK
     * @param bool   $followRedirects false makes the Disk stop at a redirect and download nothing
     *
     * @throws InvalidValue        for a malformed path or link
     * @throws Conflict            when the file exists or the parent folder is missing
     * @throws UploadLimitExceeded|InsufficientStorage
     * @throws OperationFailed     when the Disk could not download the file
     * @throws OperationTimedOut   when it is still downloading after the operation timeout
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function uploadFromUrl(string|Path $path, #[\SensitiveParameter] string $url, bool $followRedirects = true): void;
}
