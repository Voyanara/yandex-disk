<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure\Http;

use GuzzleHttp\Client;
use Http\Discovery\Exception\NotFoundException;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientInterface;

/**
 * The HTTP client used when the application gives none.
 *
 * With Guzzle installed the SDK builds it itself: a discovered Guzzle waits forever, and a total timeout would cut
 * the upload of a large file. So: a connect timeout and a stall detector (less than 1 byte/s for 60 s with curl,
 * 60 s without data otherwise), no total timeout. Any other PSR-18 client is used as discovered: set its timeouts
 * yourself and pass it to YandexDisk::create().
 *
 * @internal
 */
final class DefaultHttpClient
{
    private const int CONNECT_TIMEOUT = 10;
    private const int STALL_SECONDS = 60;

    /**
     * @throws NotFoundException when no PSR-18 client is installed
     */
    public static function create(): ClientInterface
    {
        // Guzzle 6 has no PSR-18 support: then a discovered client (for example through an adapter) is used.
        // @phpstan-ignore function.alreadyNarrowedType (true for the Guzzle 7+ in require-dev, false for Guzzle 6)
        if (!is_subclass_of(Client::class, ClientInterface::class)) {
            return Psr18ClientDiscovery::find();
        }

        $options = ['connect_timeout' => self::CONNECT_TIMEOUT, 'read_timeout' => self::STALL_SECONDS];
        if (\extension_loaded('curl')) {
            $options['curl'] = [\CURLOPT_LOW_SPEED_LIMIT => 1, \CURLOPT_LOW_SPEED_TIME => self::STALL_SECONDS];
        }

        return new Client($options);
    }
}
