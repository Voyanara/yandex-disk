<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Shared\Infrastructure\Http;

use DateTimeImmutable;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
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
use Voyanara\YandexDisk\Tests\Support\FakeNetworkException;
use Voyanara\YandexDisk\Tests\Support\FakeRequestException;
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

    public function test_a_changing_request_returns_the_status_and_the_link(): void
    {
        // Polygon 08.12.2026, 18-copy-folder.json: 202 with a Link to the operation.
        $http = new FakeHttpClient(new Response(202, [], '{"method":"GET","href":"https://cloud-api.yandex.net/v1/disk/operations/b3d1","templated":false}'));

        $answer = $this->client($http)->send('POST', '/v1/disk/resources/copy', ['from' => 'disk:/a', 'path' => 'disk:/b']);

        self::assertSame(202, $answer->status);
        self::assertSame('https://cloud-api.yandex.net/v1/disk/operations/b3d1', $answer->data['href'] ?? null);
        self::assertSame('POST', $http->lastRequest()->getMethod());
        self::assertSame('OAuth y0_test_token', $http->lastRequest()->getHeaderLine('Authorization'));
    }

    public function test_no_content_has_no_data(): void
    {
        // DELETE of a file answers 204 without a body (spec/10-files.md, trap 2), even if Swagger names a model.
        $answer = $this->client(new FakeHttpClient(new Response(204, [], 'ignored')))->send('DELETE', '/v1/disk/resources', ['path' => 'disk:/a']);

        self::assertSame(204, $answer->status);
        self::assertNull($answer->data);
    }

    public function test_an_empty_success_body_has_no_data(): void
    {
        $answer = $this->client(new FakeHttpClient(new Response(201, [], '')))->send('PUT', '/v1/disk/resources', ['path' => 'disk:/a']);

        self::assertSame(201, $answer->status);
        self::assertNull($answer->data);
    }

    public function test_a_broken_success_body_of_a_changing_request_is_unexpected(): void
    {
        $this->expectException(UnexpectedResponse::class);

        $this->client(new FakeHttpClient(new Response(201, [], '<html>')))->send('PUT', '/v1/disk/resources', ['path' => 'disk:/a']);
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function failures_of_a_sent_request(): iterable
    {
        yield 'network' => [new FakeNetworkException(new Request('DELETE', 'https://cloud-api.yandex.net/v1/disk/resources'), 'Connection reset')];
        // Guzzle reports a reset connection as RequestException, so "not sent" cannot be trusted.
        yield 'request exception' => [new FakeRequestException(new Request('DELETE', 'https://cloud-api.yandex.net/v1/disk/resources'), 'cURL error 56: Recv failure')];
        yield 'anything else' => [new \RuntimeException('Idle timeout')];
    }

    #[DataProvider('failures_of_a_sent_request')]
    public function test_a_failed_changing_request_may_have_been_applied(\Throwable $failure): void
    {
        try {
            $this->client(new FakeHttpClient($failure))->send('DELETE', '/v1/disk/resources', ['path' => 'disk:/a']);
            self::fail('Expected TransportFailed');
        } catch (TransportFailed $e) {
            self::assertTrue($e->isOutcomeUnknown());
        }
    }

    public function test_a_failed_reading_request_has_a_known_outcome(): void
    {
        try {
            $this->client(new FakeHttpClient(new FakeNetworkException(new Request('GET', 'https://cloud-api.yandex.net/v1/disk'), 'Connection reset')))->getJson('/v1/disk');
            self::fail('Expected TransportFailed');
        } catch (TransportFailed $e) {
            self::assertFalse($e->isOutcomeUnknown());
        }
    }

    public function test_a_server_failure_of_a_changing_request_may_have_been_applied(): void
    {
        try {
            $this->client(new FakeHttpClient(new Response(503)))->send('POST', '/v1/disk/resources/move', ['from' => 'disk:/a', 'path' => 'disk:/b']);
            self::fail('Expected ApiRequestFailed');
        } catch (ApiRequestFailed $e) {
            self::assertTrue($e->isOutcomeUnknown());
            self::assertSame('POST /v1/disk/resources/move', $e->operation);
        }
    }

    public function test_sends_a_json_body(): void
    {
        // spec/10-files.md, "Добавление метаинформации": PATCH with Content-Type: application/json.
        $http = new FakeHttpClient(new Response(200, [], '{"path":"disk:/a"}'));

        $answer = $this->client($http)->sendJson('PATCH', '/v1/disk/resources', ['path' => 'disk:/a'], ['custom_properties' => ['имя' => 'a/b', 'gone' => null]]);

        $request = $http->lastRequest();
        self::assertSame('PATCH', $request->getMethod());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame('{"custom_properties":{"имя":"a/b","gone":null}}', (string) $request->getBody());
        self::assertSame('path=disk%3A%2Fa', $request->getUri()->getQuery());
        self::assertSame(['path' => 'disk:/a'], $answer->data);
    }

    public function test_an_empty_json_object_stays_an_object(): void
    {
        $http = new FakeHttpClient(new Response(200, [], '{}'));

        $this->client($http)->sendJson('PATCH', '/v1/disk/public/resources/public-settings', ['path' => 'disk:/a'], new \stdClass());

        self::assertSame('{}', (string) $http->lastRequest()->getBody());
    }

    public function test_a_body_that_cannot_be_encoded_keeps_no_trace_of_it(): void
    {
        try {
            $this->client(new FakeHttpClient())->sendJson('PATCH', '/v1/disk/resources', [], ['password' => "Secret\xC3\x28"]);
            self::fail('Expected LogicException');
        } catch (LogicException $e) {
            self::assertNull($e->getPrevious());
            self::assertTraceHasNoSecret($e, 'Secret');
        }
    }

    public function test_can_ignore_the_success_body(): void
    {
        $answer = $this->client(new FakeHttpClient(new Response(200, [], 'not json')))->sendJson('PATCH', '/v1/disk/resources', [], ['a' => 1], readBody: false);

        self::assertSame(200, $answer->status);
        self::assertNull($answer->data);
    }

    public function test_a_request_without_a_body_has_no_content_type(): void
    {
        $http = new FakeHttpClient(new Response(201, [], ''));

        $this->client($http)->send('PUT', '/v1/disk/resources', ['path' => 'disk:/a']);

        self::assertFalse($http->lastRequest()->hasHeader('Content-Type'));
        self::assertSame('', (string) $http->lastRequest()->getBody());
    }

    public function test_a_failed_json_request_may_have_been_applied(): void
    {
        try {
            $this->client(new FakeHttpClient(new Response(503)))->sendJson('PATCH', '/v1/disk/resources', ['path' => 'disk:/a'], ['custom_properties' => ['a' => '1']]);
            self::fail('Expected ApiRequestFailed');
        } catch (ApiRequestFailed $e) {
            self::assertTrue($e->isOutcomeUnknown());
            self::assertSame('PATCH /v1/disk/resources', $e->operation);
        }
    }

    public function test_refuses_an_unknown_method(): void
    {
        $this->expectException(LogicException::class);

        $this->client(new FakeHttpClient())->send('TRACE', '/v1/disk');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function operation_links(): iterable
    {
        // Both forms answer on the Polygon (08.12.2026).
        yield 'path form' => ['https://cloud-api.yandex.net/v1/disk/operations/b3d176bf'];
        yield 'query form' => ['https://cloud-api.yandex.net/v1/disk/operations?id=b3d176bf'];
    }

    #[DataProvider('operation_links')]
    public function test_follows_a_link_of_the_api_as_is(string $link): void
    {
        $http = new FakeHttpClient(new Response(200, [], '{"status":"success"}'));

        $data = $this->client($http)->getJsonFrom($link, 'GET /v1/disk/operations');

        self::assertSame(['status' => 'success'], $data);
        self::assertSame($link, (string) $http->lastRequest()->getUri());
        self::assertSame('OAuth y0_test_token', $http->lastRequest()->getHeaderLine('Authorization'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreign_links(): iterable
    {
        yield 'other host' => ['https://evil.example/v1/disk/operations/1'];
        yield 'plain http' => ['http://cloud-api.yandex.net/v1/disk/operations/1'];
        yield 'look-alike host' => ['https://cloud-api.yandex.net.evil.example/v1/disk/operations/1'];
        yield 'userinfo' => ['https://x@cloud-api.yandex.net/v1/disk/operations/1'];
        yield 'outside /v1/' => ['https://cloud-api.yandex.net/robots.txt'];
        yield 'dot segments' => ['https://cloud-api.yandex.net/v1/../x'];
    }

    #[DataProvider('foreign_links')]
    public function test_never_sends_the_token_to_a_foreign_link(string $link): void
    {
        $http = new FakeHttpClient();

        try {
            $this->client($http)->getJsonFrom($link, 'GET /v1/disk/operations');
            self::fail('Expected UnexpectedResponse');
        } catch (UnexpectedResponse $e) {
            self::assertSame([], $http->sent);
            self::assertStringNotContainsString('evil', $e->getMessage());
        }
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
