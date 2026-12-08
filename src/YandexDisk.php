<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk;

use Http\Discovery\Exception\NotFoundException;
use Http\Discovery\Psr17FactoryDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Voyanara\YandexDisk\Disk\Domain\DiskInfo;
use Voyanara\YandexDisk\Disk\Infrastructure\HttpDiskInfo;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Application\ExponentialBackoff;
use Voyanara\YandexDisk\Shared\Application\RetryPolicy;
use Voyanara\YandexDisk\Shared\Domain\AccessToken;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\DefaultHttpClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ErrorMapper;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\RetryingClient;
use Voyanara\YandexDisk\Shared\Infrastructure\SystemClock;
use Voyanara\YandexDisk\Shared\Infrastructure\SystemSleeper;

/**
 * Entry point of the SDK.
 *
 *     $disk = YandexDisk::create($_ENV['YANDEX_DISK_TOKEN']);
 *     $disk->info()->freeSpace();
 *
 * Requests to the API are repeated on 429, and reading ones also on 5xx and network errors (see RetryPolicy).
 */
final readonly class YandexDisk
{
    private function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private ErrorMapper $errors,
        private ApiClient $api,
    ) {}

    /**
     * @param string|AccessToken           $token          OAuth token of Yandex ID with Disk rights
     * @param ClientInterface|null         $client         any PSR-18 client; by default Guzzle with timeouts suited to
     *                                                     large files, or a discovered client
     * @param RetryPolicy|null             $retry          by default ExponentialBackoff (3 attempts); NoRetry to disable
     * @param RequestFactoryInterface|null $requestFactory by default a discovered PSR-17 factory
     *
     * @throws InvalidValue      for a malformed token
     * @throws NotFoundException when no PSR-18 client or PSR-17 factory is installed and none is given
     */
    public static function create(
        #[\SensitiveParameter]
        string|AccessToken $token,
        ?ClientInterface $client = null,
        ?RetryPolicy $retry = null,
        ?RequestFactoryInterface $requestFactory = null,
    ): self {
        $accessToken = self::token($token);
        $clock = new SystemClock();
        $http = new RetryingClient($client ?? DefaultHttpClient::create(), $retry ?? new ExponentialBackoff(), new SystemSleeper(), $clock);
        $requests = $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory();
        $errors = new ErrorMapper($clock);

        return new self($http, $requests, $errors, new ApiClient($http, $requests, $accessToken, $errors));
    }

    /**
     * The same HTTP client and settings for another account.
     *
     * @throws InvalidValue for a malformed token
     */
    public function withToken(#[\SensitiveParameter] string|AccessToken $token): self
    {
        return new self($this->http, $this->requests, $this->errors, new ApiClient($this->http, $this->requests, self::token($token), $this->errors));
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

    private static function token(#[\SensitiveParameter] string|AccessToken $token): AccessToken
    {
        return $token instanceof AccessToken ? $token : AccessToken::fromString($token);
    }
}
