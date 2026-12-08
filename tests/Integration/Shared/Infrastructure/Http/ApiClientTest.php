<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Shared\Infrastructure\Http;

use DateTimeImmutable;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\AccessToken;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ErrorMapper;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;
use Voyanara\YandexDisk\Tests\Support\FakeHttpClient;
use Voyanara\YandexDisk\Tests\Support\FrozenClock;

final class ApiClientTest extends TestCase
{
    use AssertsNoSecretLeak;

    public function test_encodes_the_query_per_rfc_3986(): void
    {
        // A name with "&" must not become a second parameter: "a&permanently=true" would delete for good.
        $http = new FakeHttpClient(new Response(200, [], '{}'));

        $this->client($http)->getJson('/v1/disk/resources', [
            'path' => 'disk:/Отчёты/a&permanently=true #1.txt',
            'limit' => 20,
            'force_async' => false,
            'fields' => null,
        ]);

        self::assertSame(
            'path=disk%3A%2F%D0%9E%D1%82%D1%87%D1%91%D1%82%D1%8B%2Fa%26permanently%3Dtrue%20%231.txt&limit=20&force_async=false',
            $http->lastRequest()->getUri()->getQuery(),
        );
        self::assertSame('https://cloud-api.yandex.net/v1/disk/resources', (string) $http->lastRequest()->getUri()->withQuery(''));
    }

    public function test_sends_no_authorization_header_without_a_token(): void
    {
        $http = new FakeHttpClient(new Response(200, [], '{}'));

        new ApiClient($http, new Psr17Factory(), null, $this->mapper())->getJson('/v1/disk/public/resources', ['public_key' => 'k']);

        self::assertFalse($http->lastRequest()->hasHeader('Authorization'));
        self::assertSame('application/json', $http->lastRequest()->getHeaderLine('Accept'));
    }

    public function test_a_json_list_is_not_a_valid_answer(): void
    {
        $this->expectException(UnexpectedResponse::class);

        $this->client(new FakeHttpClient(new Response(200, [], '[1,2]')))->getJson('/v1/disk');
    }

    public function test_keeps_large_numbers(): void
    {
        $data = $this->client(new FakeHttpClient(new Response(200, [], '{"total_space":270582939648,"revision":1796009491704333}')))->getJson('/v1/disk');

        self::assertSame(270582939648, $data['total_space']);
        self::assertSame(1796009491704333, $data['revision']);
    }

    public function test_keeps_numbers_beyond_php_int_max_as_strings(): void
    {
        $data = $this->client(new FakeHttpClient(new Response(200, [], '{"revision":99999999999999999999}')))->getJson('/v1/disk');

        self::assertSame('99999999999999999999', $data['revision']);
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function foreign_client_failures(): iterable
    {
        yield 'RuntimeException' => [new \RuntimeException('Idle timeout reached for "https://cloud-api.yandex.net/v1/disk?path=disk%3A%2Fsecret-name"')];
        yield 'TypeError' => [new \TypeError('Unexpected type')];
    }

    #[DataProvider('foreign_client_failures')]
    public function test_any_failure_of_the_http_client_becomes_transport_failed(\Throwable $failure): void
    {
        try {
            $this->client(new FakeHttpClient($failure))->getJson('/v1/disk');
            self::fail('Expected TransportFailed');
        } catch (TransportFailed $e) {
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('secret-name', $e->getMessage());
            self::assertStringContainsString($failure::class, $e->getMessage());
        }
    }

    public function test_a_body_that_fails_to_read_becomes_transport_failed(): void
    {
        // Symfony Psr18Client streams the body lazily: reading may fail after the headers arrived.
        $body = self::createStub(StreamInterface::class);
        $body->method('__toString')->willThrowException(new \RuntimeException('Idle timeout for "https://cloud-api.yandex.net/v1/disk?path=disk%3A%2Fsecret-name"'));
        $body->method('getContents')->willThrowException(new \RuntimeException('Idle timeout for "https://cloud-api.yandex.net/v1/disk?path=disk%3A%2Fsecret-name"'));

        try {
            $this->client(new FakeHttpClient(new Response(200, [], $body)))->getJson('/v1/disk');
            self::fail('Expected TransportFailed');
        } catch (TransportFailed $e) {
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('secret-name', $e->getMessage());
        }
    }

    public function test_query_values_stay_out_of_the_trace(): void
    {
        $http = new FakeHttpClient(new Response(404, [], '{"error":"DiskNotFoundError"}'));

        try {
            $this->client($http)->getJson('/v1/disk/public/resources', ['public_key' => 'PUBSECRET']);
            self::fail('Expected NotFound');
        } catch (ApiRequestFailed $e) {
            self::assertTraceHasNoSecret($e, 'PUBSECRET');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function paths_outside_the_api(): iterable
    {
        yield 'other root' => ['/robots.txt'];
        yield 'dot segments' => ['/v1/../robots.txt'];
        yield 'query in the path' => ['/v1/disk?x=1'];
        yield 'fragment in the path' => ['/v1/disk#x'];
        yield 'encoded characters' => ['/v1/disk%2F..'];
    }

    #[DataProvider('paths_outside_the_api')]
    public function test_refuses_a_path_that_is_not_a_plain_api_path(string $path): void
    {
        $this->expectException(LogicException::class);

        $this->client(new FakeHttpClient())->getJson($path);
    }

    public function test_names_itself_in_the_user_agent(): void
    {
        $http = new FakeHttpClient(new Response(200, [], '{}'));

        $this->client($http)->getJson('/v1/disk');

        self::assertStringStartsWith('voyanara-yandex-disk/', $http->lastRequest()->getHeaderLine('User-Agent'));
    }

    private function client(FakeHttpClient $http): ApiClient
    {
        return new ApiClient($http, new Psr17Factory(), AccessToken::fromString('y0_test_token'), $this->mapper());
    }

    private function mapper(): ErrorMapper
    {
        return new ErrorMapper(new FrozenClock(new DateTimeImmutable('2026-12-09 10:00:00 UTC')));
    }
}
