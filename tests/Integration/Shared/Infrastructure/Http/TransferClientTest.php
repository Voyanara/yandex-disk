<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Shared\Infrastructure\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiError;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\InsufficientStorage;
use Voyanara\YandexDisk\Shared\Application\Exception\RateLimitExceeded;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Application\Exception\UploadLimitExceeded;
use Voyanara\YandexDisk\Shared\Application\ExponentialBackoff;
use Voyanara\YandexDisk\Shared\Application\NoRetry;
use Voyanara\YandexDisk\Shared\Application\RetryPolicy;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ErrorMapper;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\TransferClient;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;
use Voyanara\YandexDisk\Tests\Support\ChunkOnlyStream;
use Voyanara\YandexDisk\Tests\Support\FakeHttpClient;
use Voyanara\YandexDisk\Tests\Support\FakeNetworkException;
use Voyanara\YandexDisk\Tests\Support\NonSeekableStream;
use Voyanara\YandexDisk\Tests\Support\SteppingTime;

/**
 * Uploads and downloads on Yandex transfer hosts: docs-official/spec/10-files.md ("Загрузка файла на Диск",
 * "Скачивание файла с Диска"). Polygon 08.12.2026: links work without the token, a download answers 302 to
 * *.storage.yandex.net, the uploader accepts chunked bodies and answers 201 even to a second PUT on the same link.
 */
final class TransferClientTest extends TestCase
{
    use AssertsNoSecretLeak;

    private const string UPLOAD = 'https://uploader811mbaeji.disk.yandex.net/upload-target/20261208T234812.SECRETPART';
    private const string DOWNLOAD = 'https://downloader.disk.yandex.ru/disk/0a9a5018SECRETPART?uid=1&filename=a.txt';
    private const string STORAGE = 'https://mds.storage.yandex.net/get-mpfs/SECRETPART?x=1';

    private SteppingTime $time;

    /** @var list<string> */
    private array $links = [];

    protected function setUp(): void
    {
        $this->time = new SteppingTime();
    }

    public function test_uploads_without_the_token_and_with_the_size(): void
    {
        $http = new FakeHttpClient(new Response(201));

        $status = $this->client($http)->upload($this->link(self::UPLOAD), new ChunkOnlyStream('hello'), false);

        self::assertSame(201, $status);
        $request = $http->lastRequest();
        self::assertSame('PUT', $request->getMethod());
        self::assertSame(self::UPLOAD, (string) $request->getUri());
        self::assertFalse($request->hasHeader('Authorization'));
        self::assertSame('5', $request->getHeaderLine('Content-Length'));
        self::assertSame('hello', $http->sent[0]['body']);
    }

    public function test_a_body_of_unknown_size_goes_chunked(): void
    {
        $http = new FakeHttpClient(new Response(201));

        $this->client($http)->upload($this->link(self::UPLOAD), new NonSeekableStream('piped data'), false);

        self::assertSame('chunked', $http->lastRequest()->getHeaderLine('Transfer-Encoding'));
        self::assertFalse($http->lastRequest()->hasHeader('Content-Length'));
        self::assertSame('piped data', $http->sent[0]['body']);
    }

    public function test_uploads_from_the_current_position_even_when_the_client_rewinds(): void
    {
        // Guzzle and Symfony rewind a seekable body before sending: the part already read must stay unsent.
        $http = FakeHttpClient::rewinding(new Response(503), new Response(201));
        $body = new ChunkOnlyStream('HEADERdata');
        $body->seek(6);

        $this->client($http, new ExponentialBackoff())->upload($this->link(self::UPLOAD), $body, false);

        self::assertSame(['data', 'data'], array_column($http->sent, 'body'));
        self::assertSame('4', $http->lastRequest()->getHeaderLine('Content-Length'));
    }

    public function test_refuses_a_stream_positioned_past_its_end(): void
    {
        $body = new ChunkOnlyStream('abc');
        $body->seek(10);

        $this->expectException(InvalidValue::class);

        $this->client(new FakeHttpClient())->upload($this->link(self::UPLOAD), $body, false);
    }

    public function test_a_pipe_goes_chunked_whatever_size_it_reports(): void
    {
        // fstat() of a pipe or socket gives size 0: sending Content-Length: 0 would store an empty file.
        $http = new FakeHttpClient(new Response(201));
        $pipe = self::createStub(\Psr\Http\Message\StreamInterface::class);
        $pipe->method('isSeekable')->willReturn(false);
        $pipe->method('getSize')->willReturn(0);
        $pipe->method('eof')->willReturn(true);

        $this->client($http)->upload($this->link(self::UPLOAD), $pipe, false);

        self::assertSame('chunked', $http->lastRequest()->getHeaderLine('Transfer-Encoding'));
        self::assertFalse($http->lastRequest()->hasHeader('Content-Length'));
    }

    public function test_a_conflict_after_a_server_failure_keeps_the_outcome_unknown(): void
    {
        // The uploader stored the file but answered 502; the next link request (overwrite=false) answers 409.
        $http = new FakeHttpClient(new Response(502));
        $calls = 0;
        $link = static function () use (&$calls): string {
            if (++$calls > 1) {
                throw new Conflict(409, 'DiskResourceAlreadyExistsError', 'exists', null, [], 'GET /v1/disk/resources/upload');
            }

            return self::UPLOAD;
        };

        try {
            $this->client($http, new ExponentialBackoff())->upload($link, new ChunkOnlyStream('x'), false);
            self::fail('Expected ApiError');
        } catch (ApiError $e) {
            self::assertSame(502, $e->status);
            self::assertTrue($e->isOutcomeUnknown());
        }
    }

    public function test_a_conflict_after_a_rate_limit_is_a_conflict(): void
    {
        // 429 means the uploader did not take the file: a 409 next is really somebody else's file.
        $http = new FakeHttpClient(new Response(429));
        $calls = 0;
        $link = static function () use (&$calls): string {
            if (++$calls > 1) {
                throw new Conflict(409, 'DiskResourceAlreadyExistsError', 'exists', null, [], 'GET /v1/disk/resources/upload');
            }

            return self::UPLOAD;
        };

        $this->expectException(Conflict::class);

        $this->client($http, new ExponentialBackoff())->upload($link, new ChunkOnlyStream('x'), false);
    }

    public function test_accepted_is_a_success(): void
    {
        self::assertSame(202, $this->client(new FakeHttpClient(new Response(202)))->upload($this->link(self::UPLOAD), new ChunkOnlyStream('x'), false));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function uploader_failures_worth_repeating(): iterable
    {
        foreach ([429, 500, 502, 503, 504] as $status) {
            yield (string) $status => [$status];
        }
    }

    #[DataProvider('uploader_failures_worth_repeating')]
    public function test_repeats_an_upload_with_a_fresh_link_from_the_start(int $status): void
    {
        $http = new FakeHttpClient(new Response($status), new Response(201));
        $body = new ChunkOnlyStream('hello');

        $this->client($http, new ExponentialBackoff())->upload($this->link(self::UPLOAD, self::UPLOAD . '2'), $body, false);

        self::assertCount(2, $http->sent);
        self::assertSame(['hello', 'hello'], array_column($http->sent, 'body'));
        self::assertSame(self::UPLOAD . '2', (string) $http->lastRequest()->getUri());
        self::assertCount(2, $this->links, 'Every attempt asks for a new link.');
    }

    public function test_a_body_that_cannot_be_rewound_is_sent_once(): void
    {
        $http = new FakeHttpClient(new Response(503));

        try {
            $this->client($http, new ExponentialBackoff())->upload($this->link(self::UPLOAD), new NonSeekableStream('x'), true);
            self::fail('Expected ApiError');
        } catch (ApiError $e) {
            self::assertSame(503, $e->status);
            self::assertTrue($e->isOutcomeUnknown());
        }

        self::assertCount(1, $http->sent);
    }

    /**
     * @return iterable<string, array{int, class-string}>
     */
    public static function uploader_failures_not_repeated(): iterable
    {
        yield '412' => [412, ApiError::class];
        yield '413' => [413, UploadLimitExceeded::class];
        yield '507' => [507, InsufficientStorage::class];
        yield '401 is about the link, not the token' => [401, ApiError::class];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('uploader_failures_not_repeated')]
    public function test_does_not_repeat_other_failures(int $status, string $class): void
    {
        $http = new FakeHttpClient(new Response($status));

        try {
            $this->client($http, new ExponentialBackoff())->upload($this->link(self::UPLOAD), new ChunkOnlyStream('x'), true);
            self::fail('Expected ' . $class);
        } catch (\Throwable $e) {
            self::assertInstanceOf($class, $e);
            self::assertStringContainsString('uploader811mbaeji.disk.yandex.net', $e->getMessage());
            self::assertStringNotContainsString('SECRETPART', $e->getMessage());
            self::assertStringNotContainsString('token', $e->getMessage());
        }

        self::assertCount(1, $http->sent);
    }

    public function test_a_network_failure_is_repeated_only_when_overwriting(): void
    {
        $http = new FakeHttpClient($this->networkFailure(), new Response(201));

        $this->client($http, new ExponentialBackoff())->upload($this->link(self::UPLOAD), new ChunkOnlyStream('x'), true);

        self::assertCount(2, $http->sent);
    }

    public function test_a_network_failure_without_overwrite_has_an_unknown_outcome(): void
    {
        // A second attempt with overwrite=false would answer 409 if the first one actually got through.
        $http = new FakeHttpClient($this->networkFailure());

        try {
            $this->client($http, new ExponentialBackoff())->upload($this->link(self::UPLOAD), new ChunkOnlyStream('x'), false);
            self::fail('Expected TransportFailed');
        } catch (TransportFailed $e) {
            self::assertTrue($e->isOutcomeUnknown());
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('SECRETPART', $e->getMessage());
        }

        self::assertCount(1, $http->sent);
    }

    public function test_gives_up_when_the_policy_says_so(): void
    {
        $http = new FakeHttpClient(new Response(429, ['Retry-After' => '1']));

        $this->expectException(RateLimitExceeded::class);

        $this->client($http, new NoRetry())->upload($this->link(self::UPLOAD), new ChunkOnlyStream('x'), true);
    }

    public function test_attempts_are_limited_whatever_the_policy(): void
    {
        $http = new FakeHttpClient(...array_fill(0, 12, new Response(503)));
        $always = new class implements RetryPolicy {
            public function delay(int $retry, ?int $retryAfter): float
            {
                return 0.0;
            }
        };

        try {
            $this->client($http, $always)->upload($this->link(self::UPLOAD), new ChunkOnlyStream('x'), true);
            self::fail('Expected ApiError');
        } catch (ApiError) {
            self::assertCount(10, $http->sent);
        }
    }

    public function test_refuses_an_upload_link_outside_yandex(): void
    {
        $http = new FakeHttpClient();

        $this->expectException(UnexpectedResponse::class);

        try {
            $this->client($http)->upload($this->link('https://evil.example/upload'), new ChunkOnlyStream('x'), false);
        } finally {
            self::assertSame([], $http->sent);
        }
    }

    public function test_downloads_through_a_redirect_without_the_token(): void
    {
        // Polygon 08.12.2026: downloader.disk.yandex.ru answers 302 to mds.storage.yandex.net.
        $http = new FakeHttpClient(new Response(302, ['Location' => self::STORAGE]), new Response(200, [], 'ok'));

        $body = $this->client($http)->download($this->link(self::DOWNLOAD));

        self::assertSame('ok', (string) $body);
        self::assertSame([self::DOWNLOAD, self::STORAGE], array_map(static fn(array $sent): string => (string) $sent['request']->getUri(), $http->sent));
        foreach ($http->sent as $sent) {
            self::assertFalse($sent['request']->hasHeader('Authorization'));
            self::assertSame('GET', $sent['request']->getMethod());
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function relative_locations(): iterable
    {
        // Base: https://downloader.disk.yandex.ru/disk/0a9a5018SECRETPART?uid=1&filename=a.txt (RFC 3986 §5.4).
        yield 'query only' => ['?sig=2', 'https://downloader.disk.yandex.ru/disk/0a9a5018SECRETPART?sig=2'];
        yield 'relative path' => ['other/b?x=1', 'https://downloader.disk.yandex.ru/disk/other/b?x=1'];
        yield 'dot segments' => ['./c/../d', 'https://downloader.disk.yandex.ru/disk/d'];
        yield 'dot dot above the root' => ['../../../e', 'https://downloader.disk.yandex.ru/e'];
        yield 'absolute path with dots' => ['/a/./b/../c', 'https://downloader.disk.yandex.ru/a/c'];
        yield 'trailing dot dot' => ['f/..', 'https://downloader.disk.yandex.ru/disk/'];
        yield 'dot dot to the root' => ['..', 'https://downloader.disk.yandex.ru/'];
    }

    #[DataProvider('relative_locations')]
    public function test_resolves_relative_references(string $location, string $expected): void
    {
        $http = new FakeHttpClient(new Response(302, ['Location' => $location]), new Response(200, [], 'ok'));

        $this->client($http)->download($this->link(self::DOWNLOAD));

        self::assertSame($expected, (string) $http->lastRequest()->getUri());
    }

    public function test_a_fragment_only_location_is_refused(): void
    {
        $this->expectException(UnexpectedResponse::class);

        $this->client(new FakeHttpClient(new Response(302, ['Location' => '#top'])))->download($this->link(self::DOWNLOAD));
    }

    public function test_resolves_a_relative_location(): void
    {
        $http = new FakeHttpClient(new Response(302, ['Location' => '/disk/other?x=1']), new Response(200, [], 'ok'));

        $this->client($http)->download($this->link(self::DOWNLOAD));

        self::assertSame('https://downloader.disk.yandex.ru/disk/other?x=1', (string) $http->lastRequest()->getUri());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreign_locations(): iterable
    {
        yield 'other host' => ['https://evil.example/file'];
        yield 'plain http' => ['http://mds.storage.yandex.net/file'];
        yield 'the api host' => ['https://cloud-api.yandex.net/v1/disk'];
        yield 'protocol-relative to another host' => ['//evil.example/file'];
        yield 'empty' => [''];
    }

    #[DataProvider('foreign_locations')]
    public function test_refuses_a_redirect_outside_yandex_transfer_hosts(string $location): void
    {
        $http = new FakeHttpClient(new Response(302, ['Location' => $location]));

        $this->expectException(UnexpectedResponse::class);

        try {
            $this->client($http)->download($this->link(self::DOWNLOAD));
        } finally {
            self::assertCount(1, $http->sent);
        }
    }

    public function test_follows_at_most_three_redirects(): void
    {
        $http = new FakeHttpClient(...array_fill(0, 5, new Response(302, ['Location' => self::STORAGE])));

        $this->expectException(UnexpectedResponse::class);

        try {
            $this->client($http)->download($this->link(self::DOWNLOAD));
        } finally {
            self::assertCount(4, $http->sent);
        }
    }

    public function test_repeats_a_download_with_a_fresh_link_before_the_body_is_given(): void
    {
        $http = new FakeHttpClient($this->networkFailure(), new Response(503), new Response(200, [], 'ok'));

        $body = $this->client($http, new ExponentialBackoff())->download($this->link(self::DOWNLOAD));

        self::assertSame('ok', (string) $body);
        self::assertCount(3, $this->links);
    }

    public function test_a_failed_download_has_a_known_outcome(): void
    {
        try {
            // A static link source: the test object itself must not hold the link, it is in the trace too.
            $this->client(new FakeHttpClient($this->networkFailure()))->download(static fn(): string => self::DOWNLOAD);
            self::fail('Expected TransportFailed');
        } catch (TransportFailed $e) {
            self::assertFalse($e->isOutcomeUnknown());
            self::assertTraceHasNoSecret($e, 'SECRETPART');
        }
    }

    public function test_a_missing_file_is_an_error(): void
    {
        $this->expectException(ApiError::class);

        $this->client(new FakeHttpClient(new Response(410)))->download($this->link(self::DOWNLOAD));
    }

    public function test_an_informational_answer_is_unexpected(): void
    {
        $this->expectException(UnexpectedResponse::class);

        $this->client(new FakeHttpClient(new Response(304)))->download($this->link(self::DOWNLOAD));
    }

    private function client(FakeHttpClient $http, ?RetryPolicy $retry = null): TransferClient
    {
        return new TransferClient($http, new Psr17Factory(), new ErrorMapper($this->time), $retry ?? new NoRetry(), $this->time, $this->time);
    }

    /**
     * A source of links that hands out the given ones in turn (the last one repeats) and counts the calls.
     *
     * @return \Closure(): string
     */
    private function link(string ...$links): \Closure
    {
        return function () use ($links): string {
            $this->links[] = $links[min(\count($this->links), \count($links) - 1)];

            return $this->links[\count($this->links) - 1];
        };
    }

    private function networkFailure(): FakeNetworkException
    {
        return new FakeNetworkException(new Request('PUT', self::UPLOAD), 'cURL error 56: Recv failure for ' . self::UPLOAD);
    }
}
