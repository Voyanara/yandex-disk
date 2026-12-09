<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk;

use Http\Discovery\Exception\NotFoundException;
use Http\Discovery\Psr17FactoryDiscovery;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Voyanara\YandexDisk\Disk\Application\Operations;
use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Disk\Application\Trash;
use Voyanara\YandexDisk\Disk\Domain\DiskInfo;
use Voyanara\YandexDisk\Disk\Infrastructure\HttpDiskInfo;
use Voyanara\YandexDisk\Disk\Infrastructure\HttpOperations;
use Voyanara\YandexDisk\Disk\Infrastructure\HttpResources;
use Voyanara\YandexDisk\Disk\Infrastructure\HttpTransfers;
use Voyanara\YandexDisk\Disk\Infrastructure\HttpTrash;
use Voyanara\YandexDisk\Publication\Application\Publications;
use Voyanara\YandexDisk\Publication\Application\PublicResources;
use Voyanara\YandexDisk\Publication\Infrastructure\HttpPublications;
use Voyanara\YandexDisk\Publication\Infrastructure\HttpPublicResources;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Application\ExponentialBackoff;
use Voyanara\YandexDisk\Shared\Application\RetryPolicy;
use Voyanara\YandexDisk\Shared\Application\Sleeper;
use Voyanara\YandexDisk\Shared\Domain\AccessToken;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\DefaultHttpClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ErrorMapper;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\RetryingClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\TransferClient;
use Voyanara\YandexDisk\Shared\Infrastructure\SystemClock;
use Voyanara\YandexDisk\Shared\Infrastructure\SystemSleeper;

/**
 * Entry point of the SDK.
 *
 *     $disk = YandexDisk::create($_ENV['YANDEX_DISK_TOKEN']);
 *     $disk->info()->freeSpace();
 *     $disk->transfers()->upload('app:/backups/db.sql.gz', fopen('db.sql.gz', 'rb'));
 *
 * Requests to the API are repeated on 429, and reading ones also on 5xx and network errors (see RetryPolicy).
 * The groups (resources(), transfers(), trash(), …) are cheap: take them where you need them.
 */
final readonly class YandexDisk
{
    private ApiClient $api;
    private HttpOperations $operations;
    private TransferClient $transferClient;

    private function __construct(
        private ClientInterface $client,
        private RetryPolicy $retry,
        private RequestFactoryInterface $requests,
        private Sleeper $sleeper,
        private ClockInterface $clock,
        private float $operationTimeout,
        #[\SensitiveParameter]
        ?AccessToken $token,
    ) {
        $errors = new ErrorMapper($clock);
        $this->api = new ApiClient(new RetryingClient($client, $retry, $sleeper, $clock), $requests, $token, $errors);
        $this->operations = new HttpOperations($this->api, $sleeper, $clock, $operationTimeout);
        $this->transferClient = new TransferClient($client, $requests, $errors, $retry, $sleeper, $clock);
    }

    /**
     * @param string|AccessToken           $token            OAuth token of Yandex ID with Disk rights
     * @param ClientInterface|null         $client           any PSR-18 client; by default Guzzle with timeouts suited
     *                                                       to large files, or a discovered client. A client that
     *                                                       follows redirects itself (Symfony HttpClient) should have
     *                                                       "max_redirects" set to 0, so the SDK checks every host
     * @param RetryPolicy|null             $retry            by default ExponentialBackoff (3 attempts); NoRetry to
     *                                                       disable
     * @param RequestFactoryInterface|null $requestFactory   by default a discovered PSR-17 factory; when it also
     *                                                       creates streams, it is used for upload resources too
     * @param float                        $operationTimeout seconds to wait for one asynchronous operation (copying,
     *                                                       moving or deleting a folder, restoring from or emptying the
     *                                                       Trash) before OperationTimedOut
     *
     * @throws InvalidValue      for a malformed token or a negative timeout
     * @throws NotFoundException when no PSR-18 client or PSR-17 factory is installed and none is given
     */
    public static function create(
        #[\SensitiveParameter]
        string|AccessToken $token,
        ?ClientInterface $client = null,
        ?RetryPolicy $retry = null,
        ?RequestFactoryInterface $requestFactory = null,
        float $operationTimeout = 600.0,
    ): self {
        if (!is_finite($operationTimeout) || $operationTimeout < 0) {
            throw new InvalidValue('Invalid operation timeout: expected a finite number of seconds, 0 or more.');
        }

        // Checked before any discovery: a malformed token is reported as such even without an HTTP client installed.
        $token = self::token($token);

        return new self(
            $client ?? DefaultHttpClient::create(),
            $retry ?? new ExponentialBackoff(),
            $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory(),
            new SystemSleeper(),
            new SystemClock(),
            $operationTimeout,
            $token,
        );
    }

    /**
     * Public resources of other people without any token: meta, listing and download by public key or link.
     *
     *     YandexDisk::anonymous()->downloadTo('https://yadi.sk/d/AaaBbb1122Ccc', null, 'report.pdf');
     *
     * @throws NotFoundException when no PSR-18 client or PSR-17 factory is installed and none is given
     */
    public static function anonymous(
        ?ClientInterface $client = null,
        ?RetryPolicy $retry = null,
        ?RequestFactoryInterface $requestFactory = null,
    ): PublicResources {
        $disk = new self(
            $client ?? DefaultHttpClient::create(),
            $retry ?? new ExponentialBackoff(),
            $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory(),
            new SystemSleeper(),
            new SystemClock(),
            0.0,
            null,
        );

        return $disk->publicResources();
    }

    /**
     * The same HTTP client and settings for another account.
     *
     * @throws InvalidValue for a malformed token
     */
    public function withToken(#[\SensitiveParameter] string|AccessToken $token): self
    {
        return new self($this->client, $this->retry, $this->requests, $this->sleeper, $this->clock, $this->operationTimeout, self::token($token));
    }

    /**
     * Space and limits of the Disk. Needs the right cloud_api:disk.info (or disk.read).
     *
     * @see https://yandex.ru/dev/disk-api/doc/ru/reference/capacity
     *
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function info(): DiskInfo
    {
        return new HttpDiskInfo($this->api)->fetch();
    }

    /**
     * Files and folders: metadata, listing, folders, copying, moving, deleting.
     */
    public function resources(): Resources
    {
        return new HttpResources($this->api, $this->operations);
    }

    /**
     * File contents: streamed uploads and downloads.
     *
     * @throws NotFoundException when the request factory does not create streams and no PSR-17 stream factory is
     *                           installed
     */
    public function transfers(): Transfers
    {
        $streams = $this->requests instanceof StreamFactoryInterface ? $this->requests : Psr17FactoryDiscovery::findStreamFactory();

        return new HttpTransfers($this->api, $this->transferClient, $streams, $this->operations);
    }

    /**
     * The Trash: listing, restoring, deleting for good, emptying.
     */
    public function trash(): Trash
    {
        return new HttpTrash($this->api, $this->operations);
    }

    /**
     * Public links to your resources: publish, unpublish, list.
     */
    public function publications(): Publications
    {
        return new HttpPublications($this->api);
    }

    /**
     * Resources published by anyone, by public key or link. The token is sent along (to cloud-api.yandex.net only);
     * use anonymous() for no token at all.
     */
    public function publicResources(): PublicResources
    {
        return new HttpPublicResources($this->api, $this->transferClient, $this->operations->settle(...));
    }

    /**
     * Asynchronous operations, for one that outlived the operation timeout.
     */
    public function operations(): Operations
    {
        return $this->operations;
    }

    private static function token(#[\SensitiveParameter] string|AccessToken $token): AccessToken
    {
        return $token instanceof AccessToken ? $token : AccessToken::fromString($token);
    }
}
