<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Shared\Infrastructure\Http;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\DefaultHttpClient;

/**
 * A discovered client usually has no timeout (Guzzle waits forever), and a total timeout would cut large uploads.
 * When Guzzle is installed the SDK builds it itself: a connect timeout and a stall detector, no total timeout.
 */
final class DefaultHttpClientTest extends TestCase
{
    public function test_builds_guzzle_without_a_total_timeout_but_with_a_stall_detector(): void
    {
        if (!class_exists(Client::class)) {
            self::markTestSkipped('Guzzle is not installed (core-only run).');
        }

        $client = DefaultHttpClient::create();

        self::assertInstanceOf(Client::class, $client);
        self::assertSame(10, $client->getConfig('connect_timeout'));
        self::assertSame(60, $client->getConfig('read_timeout'));
        self::assertNull($client->getConfig('timeout'));
        self::assertSame([\CURLOPT_LOW_SPEED_LIMIT => 1, \CURLOPT_LOW_SPEED_TIME => 60], $client->getConfig('curl'));
    }
}
