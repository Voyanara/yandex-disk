<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Shared\Infrastructure\Http;

use DateTimeImmutable;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use RuntimeException;
use Voyanara\YandexDisk\Shared\Application\ExponentialBackoff;
use Voyanara\YandexDisk\Shared\Application\RetryPolicy;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\RetryingClient;
use Voyanara\YandexDisk\Tests\Support\FakeHttpClient;
use Voyanara\YandexDisk\Tests\Support\FakeNetworkException;
use Voyanara\YandexDisk\Tests\Support\FrozenClock;
use Voyanara\YandexDisk\Tests\Support\NonSeekableStream;
use Voyanara\YandexDisk\Tests\Support\RecordingSleeper;

/**
 * Retries are decided by the operation, not only by the HTTP method (decision of 08.12.2026, CLAUDE.md "Повторы"):
 * reading requests are repeated on 429, 5xx and network errors; changing requests only on 429, because a 5xx or a
 * dropped connection may come after the change was applied (a repeated DELETE would answer 404, a repeated copy
 * would copy twice).
 */
final class RetryingClientTest extends TestCase
{
    private RecordingSleeper $sleeper;

    protected function setUp(): void
    {
        $this->sleeper = new RecordingSleeper();
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function retried(): iterable
    {
        foreach (['GET', 'HEAD'] as $method) {
            foreach ([429, 500, 502, 503, 504] as $status) {
                yield $method . ' ' . $status => [$method, $status];
            }
        }

        foreach (['PUT', 'POST', 'PATCH', 'DELETE'] as $method) {
            yield $method . ' 429' => [$method, 429];
        }
    }

    #[DataProvider('retried')]
    public function test_retries_and_returns_the_successful_answer(string $method, int $status): void
    {
        $http = new FakeHttpClient(new Response($status), new Response(200, [], 'ok'));

        $response = $this->client($http)->sendRequest(new Request($method, 'https://cloud-api.yandex.net/v1/disk'));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(2, $http->sent);
        self::assertCount(1, $this->sleeper->pauses);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function not_retried(): iterable
    {
        foreach (['PUT', 'POST', 'PATCH', 'DELETE'] as $method) {
            foreach ([500, 502, 503, 504] as $status) {
                yield $method . ' ' . $status . ' (outcome unknown)' => [$method, $status];
            }
        }

        foreach ([400, 401, 403, 404, 409, 412, 413, 423, 501, 507] as $status) {
            yield 'GET ' . $status => ['GET', $status];
        }
    }

    #[DataProvider('not_retried')]
    public function test_returns_the_answer_without_retrying(string $method, int $status): void
    {
        $http = new FakeHttpClient(new Response($status));

        $response = $this->client($http)->sendRequest(new Request($method, 'https://cloud-api.yandex.net/v1/disk/resources'));

        self::assertSame($status, $response->getStatusCode());
        self::assertCount(1, $http->sent);
        self::assertSame([], $this->sleeper->pauses);
    }

    public function test_retries_a_reading_request_after_a_network_error(): void
    {
        $request = new Request('GET', 'https://cloud-api.yandex.net/v1/disk');
        $http = new FakeHttpClient(new FakeNetworkException($request), new Response(200));

        self::assertSame(200, $this->client($http)->sendRequest($request)->getStatusCode());
        self::assertCount(2, $http->sent);
    }

    public function test_rethrows_a_network_error_of_a_changing_request_at_once(): void
    {
        $request = new Request('POST', 'https://cloud-api.yandex.net/v1/disk/resources/copy');
        $http = new FakeHttpClient(new FakeNetworkException($request), new Response(201));

        try {
            $this->client($http)->sendRequest($request);
            self::fail('Expected the network exception');
        } catch (FakeNetworkException) {
            self::assertCount(1, $http->sent);
        }
    }

    public function test_rethrows_the_last_network_error_when_attempts_run_out(): void
    {
        $request = new Request('GET', 'https://cloud-api.yandex.net/v1/disk');
        $http = new FakeHttpClient(new FakeNetworkException($request), new FakeNetworkException($request), new FakeNetworkException($request, 'last'));

        try {
            $this->client($http)->sendRequest($request);
            self::fail('Expected the network exception');
        } catch (FakeNetworkException $e) {
            self::assertSame('last', $e->getMessage());
            self::assertCount(3, $http->sent);
        }
    }

    public function test_retries_any_client_error_of_a_reading_request(): void
    {
        // Guzzle reports a reset connection or a broken HTTP/2 stream as RequestException, not NetworkException.
        $request = new Request('GET', 'https://cloud-api.yandex.net/v1/disk');
        $http = new FakeHttpClient($this->requestException($request), new Response(200));

        self::assertSame(200, $this->client($http)->sendRequest($request)->getStatusCode());
        self::assertCount(2, $http->sent);
    }

    public function test_rethrows_any_client_error_of_a_changing_request_at_once(): void
    {
        $request = new Request('DELETE', 'https://cloud-api.yandex.net/v1/disk/resources');
        $http = new FakeHttpClient($this->requestException($request), new Response(204));

        try {
            $this->client($http)->sendRequest($request);
            self::fail('Expected the client exception');
        } catch (RequestExceptionInterface) {
            self::assertCount(1, $http->sent);
        }
    }

    public function test_recognises_a_lower_case_method(): void
    {
        $http = new FakeHttpClient(new Response(503), new Response(200));

        $this->client($http)->sendRequest(new Request('get', 'https://cloud-api.yandex.net/v1/disk'));

        self::assertCount(2, $http->sent);
    }

    public function test_retries_head_after_a_network_error(): void
    {
        $request = new Request('HEAD', 'https://cloud-api.yandex.net/v1/disk');
        $http = new FakeHttpClient(new FakeNetworkException($request), new Response(200));

        $this->client($http)->sendRequest($request);

        self::assertCount(2, $http->sent);
    }

    public function test_stops_after_ten_attempts_whatever_the_policy_says(): void
    {
        $alwaysRetry = new class implements RetryPolicy {
            public function delay(int $retry, ?int $retryAfter): float
            {
                return 0.0;
            }
        };
        $http = new FakeHttpClient(...array_fill(0, 20, new Response(429)));

        $response = new RetryingClient($http, $alwaysRetry, $this->sleeper, $this->clock())
            ->sendRequest(new Request('GET', 'https://cloud-api.yandex.net/v1/disk'));

        self::assertSame(429, $response->getStatusCode());
        self::assertCount(10, $http->sent);
    }

    public function test_a_non_finite_pause_stops_the_repetitions(): void
    {
        $nan = new class implements RetryPolicy {
            public function delay(int $retry, ?int $retryAfter): float
            {
                return \NAN;
            }
        };
        $http = new FakeHttpClient(new Response(503), new Response(200));

        new RetryingClient($http, $nan, $this->sleeper, $this->clock())->sendRequest(new Request('GET', 'https://cloud-api.yandex.net/v1/disk'));

        self::assertCount(1, $http->sent);
        self::assertSame([], $this->sleeper->pauses);
    }

    public function test_a_negative_pause_becomes_zero(): void
    {
        $negative = new class implements RetryPolicy {
            public function delay(int $retry, ?int $retryAfter): ?float
            {
                return $retry === 1 ? -5.0 : null;
            }
        };
        $http = new FakeHttpClient(new Response(503), new Response(200));

        new RetryingClient($http, $negative, $this->sleeper, $this->clock())->sendRequest(new Request('GET', 'https://cloud-api.yandex.net/v1/disk'));

        self::assertSame([0.0], $this->sleeper->pauses);
    }

    public function test_sends_the_body_again_from_its_original_position(): void
    {
        $request = new Request('PATCH', 'https://cloud-api.yandex.net/v1/disk/resources', [], 'skip:{"a":"1"}');
        $request->getBody()->seek(5);
        $http = new FakeHttpClient(new Response(429), new Response(200));

        $this->client($http)->sendRequest($request);

        self::assertSame('{"a":"1"}', $http->sent[0]['body']);
        self::assertSame('{"a":"1"}', $http->sent[1]['body']);
    }

    private function requestException(RequestInterface $request): RequestExceptionInterface
    {
        return new class ($request) extends RuntimeException implements RequestExceptionInterface {
            public function __construct(private readonly RequestInterface $request)
            {
                parent::__construct('Connection reset by peer');
            }

            public function getRequest(): RequestInterface
            {
                return $this->request;
            }
        };
    }

    public function test_returns_the_last_error_answer_when_attempts_run_out(): void
    {
        $http = new FakeHttpClient(new Response(503), new Response(503), new Response(503, [], 'last'));

        $response = $this->client($http)->sendRequest(new Request('GET', 'https://cloud-api.yandex.net/v1/disk'));

        self::assertSame('last', (string) $response->getBody());
        self::assertCount(3, $http->sent);
        self::assertCount(2, $this->sleeper->pauses);
    }

    public function test_waits_as_long_as_retry_after_asks(): void
    {
        $http = new FakeHttpClient(new Response(429, ['Retry-After' => '2']), new Response(200));

        $this->client($http)->sendRequest(new Request('GET', 'https://cloud-api.yandex.net/v1/disk'));

        self::assertSame([2.0], $this->sleeper->pauses);
    }

    public function test_honours_retry_after_of_503(): void
    {
        $http = new FakeHttpClient(new Response(503, ['Retry-After' => 'Wed, 09 Dec 2026 10:00:05 GMT']), new Response(200));

        $this->client($http)->sendRequest(new Request('GET', 'https://cloud-api.yandex.net/v1/disk'));

        self::assertSame([5.0], $this->sleeper->pauses);
    }

    public function test_gives_up_at_once_when_retry_after_is_too_long(): void
    {
        $http = new FakeHttpClient(new Response(429, ['Retry-After' => '3600']), new Response(200));

        $response = $this->client($http)->sendRequest(new Request('GET', 'https://cloud-api.yandex.net/v1/disk'));

        self::assertSame(429, $response->getStatusCode());
        self::assertCount(1, $http->sent);
        self::assertSame([], $this->sleeper->pauses);
    }

    public function test_sends_the_same_body_again(): void
    {
        $request = new Request('PATCH', 'https://cloud-api.yandex.net/v1/disk/resources', [], '{"custom_properties":{"a":"1"}}');
        $http = new FakeHttpClient(new Response(429), new Response(200));

        $this->client($http)->sendRequest($request);

        self::assertSame('{"custom_properties":{"a":"1"}}', $http->sent[1]['body']);
    }

    public function test_does_not_retry_a_body_that_cannot_be_rewound(): void
    {
        $http = new FakeHttpClient(new Response(429), new Response(200));
        $request = new Request('POST', 'https://cloud-api.yandex.net/v1/disk/resources/upload', [], new NonSeekableStream('data'));

        $response = $this->client($http)->sendRequest($request);

        self::assertSame(429, $response->getStatusCode());
        self::assertCount(1, $http->sent);
    }

    private function client(FakeHttpClient $http): RetryingClient
    {
        return new RetryingClient(
            $http,
            new ExponentialBackoff(randomizer: new Randomizer(new Xoshiro256StarStar(7))),
            $this->sleeper,
            $this->clock(),
        );
    }

    private function clock(): FrozenClock
    {
        return new FrozenClock(new DateTimeImmutable('2026-12-09 10:00:00 UTC'));
    }
}
