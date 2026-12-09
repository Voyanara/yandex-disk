<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration;

use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\UploadStatus;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiError;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationTimedOut;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\Unauthorized;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Application\ExponentialBackoff;
use Voyanara\YandexDisk\Shared\Application\NoRetry;
use Voyanara\YandexDisk\Shared\Domain\AccessToken;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;
use Voyanara\YandexDisk\Tests\Support\FakeHttpClient;
use Voyanara\YandexDisk\Tests\Support\FakeNetworkException;
use Voyanara\YandexDisk\YandexDisk;

/**
 * The first method end to end: YandexDisk::create(...)->info(), GET /v1/disk.
 * Reference answer: the Polygon run of 08.12.2026 (tests/Fixtures/disk/disk.json, personal fields masked).
 */
final class YandexDiskTest extends TestCase
{
    use AssertsNoSecretLeak;

    private const string TOKEN = 'y0_AgAAAAAAtestTOKENvalue0123456789abcdef';

    public function test_reads_the_disk_information(): void
    {
        $http = new FakeHttpClient(new Response(200, ['Content-Type' => 'application/json'], $this->fixture()));

        $info = YandexDisk::create(self::TOKEN, $http, new NoRetry())->info();

        self::assertSame(270582939648, $info->totalSpace);
        self::assertSame(137563817553, $info->usedSpace);
        self::assertSame(0, $info->trashSize);
        self::assertSame(53687091200, $info->maxFileSize);
        self::assertSame(53687091200, $info->paidMaxFileSize);
        self::assertFalse($info->isPaid);
        self::assertSame('disk:/Загрузки/', $info->systemFolders['downloads'] ?? null);
        self::assertSame(270582939648 - 137563817553, $info->freeSpace());
        self::assertArrayHasKey('monthly_traffic_limit', $info->extra);
    }

    public function test_sends_an_authorised_get_to_the_api(): void
    {
        $http = new FakeHttpClient(new Response(200, [], $this->fixture()));

        YandexDisk::create(self::TOKEN, $http, new NoRetry())->info();

        $request = $http->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://cloud-api.yandex.net/v1/disk', (string) $request->getUri());
        self::assertSame('OAuth ' . self::TOKEN, $request->getHeaderLine('Authorization'));
    }

    public function test_accepts_a_ready_token_object(): void
    {
        $http = new FakeHttpClient(new Response(200, [], $this->fixture()));

        YandexDisk::create(AccessToken::fromString(self::TOKEN), $http, new NoRetry())->info();

        self::assertSame('OAuth ' . self::TOKEN, $http->lastRequest()->getHeaderLine('Authorization'));
    }

    public function test_refuses_a_malformed_token_at_once(): void
    {
        $this->expectException(InvalidValue::class);

        YandexDisk::create("y0_token\n");
    }

    public function test_another_account_uses_its_own_token(): void
    {
        $http = new FakeHttpClient(new Response(200, [], $this->fixture()), new Response(200, [], $this->fixture()));
        $first = YandexDisk::create(self::TOKEN, $http, new NoRetry());

        $first->withToken('y0_second_account_token_value')->info();
        $second = $http->lastRequest()->getHeaderLine('Authorization');
        $first->info();

        self::assertSame('OAuth y0_second_account_token_value', $second);
        self::assertSame('OAuth ' . self::TOKEN, $http->lastRequest()->getHeaderLine('Authorization'));
    }

    public function test_reports_a_revoked_token(): void
    {
        $http = new FakeHttpClient(new Response(401, [], '{"message":"Не авторизован.","description":"Unauthorized","error":"UnauthorizedError"}'));

        try {
            YandexDisk::create(self::TOKEN, $http, new NoRetry())->info();
            self::fail('Expected Unauthorized');
        } catch (Unauthorized $e) {
            self::assertSame('GET /v1/disk', $e->operation);
            self::assertNoSecretLeak($e, self::TOKEN);
            self::assertTraceHasNoSecret($e, self::TOKEN);
        }
    }

    public function test_network_error_keeps_the_token_out_of_the_exception(): void
    {
        $request = new Request('GET', 'https://cloud-api.yandex.net/v1/disk', ['Authorization' => 'OAuth ' . self::TOKEN]);
        $http = new FakeHttpClient(new FakeNetworkException($request));

        try {
            YandexDisk::create(self::TOKEN, $http, new NoRetry())->info();
            self::fail('Expected TransportFailed');
        } catch (TransportFailed $e) {
            self::assertNull($e->getPrevious());
            self::assertNoSecretLeak($e, self::TOKEN);
            self::assertTraceHasNoSecret($e, self::TOKEN);
        }
    }

    public function test_the_client_itself_does_not_leak_the_token(): void
    {
        self::assertNoSecretLeak(YandexDisk::create(self::TOKEN, new FakeHttpClient(), new NoRetry()), self::TOKEN);
    }

    public function test_repeats_a_reading_request_after_a_server_failure(): void
    {
        $http = new FakeHttpClient(new Response(503), new Response(200, [], $this->fixture()));

        YandexDisk::create(self::TOKEN, $http, new ExponentialBackoff(baseDelay: 0.001, maxDelay: 0.001))->info();

        self::assertCount(2, $http->sent);
    }

    public function test_no_retry_policy_reports_the_first_failure(): void
    {
        $this->expectException(ApiError::class);

        YandexDisk::create(self::TOKEN, new FakeHttpClient(new Response(503)), new NoRetry())->info();
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function unusable_answers(): iterable
    {
        yield 'broken JSON' => [200, '{"total_space":'];
        yield 'redirect' => [302, ''];
    }

    #[DataProvider('unusable_answers')]
    public function test_reports_an_unusable_answer(int $status, string $body): void
    {
        $this->expectException(UnexpectedResponse::class);

        YandexDisk::create(self::TOKEN, new FakeHttpClient(new Response($status, [], $body)), new NoRetry())->info();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function wrong_required_fields(): iterable
    {
        yield 'missing' => ['{"used_space":1}', 'has no "total_space" field'];
        yield 'a string' => ['{"total_space":"a lot","used_space":1}', '"total_space"'];
        yield 'a float' => ['{"total_space":1.0e11,"used_space":1}', '"total_space"'];
        yield 'negative' => ['{"total_space":10,"used_space":-1}', '"used_space"'];
    }

    #[DataProvider('wrong_required_fields')]
    public function test_names_the_wrong_field(string $body, string $expected): void
    {
        try {
            YandexDisk::create(self::TOKEN, new FakeHttpClient(new Response(200, [], $body)), new NoRetry())->info();
            self::fail('Expected UnexpectedResponse');
        } catch (UnexpectedResponse $e) {
            self::assertStringContainsString($expected, $e->getMessage());
        }
    }

    public function test_an_unusual_optional_field_does_not_break_the_answer(): void
    {
        // -1 often means "no limit"; trash_size is not guaranteed by the documentation (90-objects.md, Disk).
        $http = new FakeHttpClient(new Response(200, [], '{"total_space":10,"used_space":1,"max_file_size":-1,"paid_max_file_size":"big"}'));

        $info = YandexDisk::create(self::TOKEN, $http, new NoRetry())->info();

        self::assertNull($info->maxFileSize);
        self::assertNull($info->paidMaxFileSize);
        self::assertNull($info->trashSize);
    }

    public function test_optional_fields_may_be_missing(): void
    {
        $http = new FakeHttpClient(new Response(200, [], '{"total_space":10,"used_space":1,"trash_size":0,"system_folders":{"downloads":"disk:/D/","bad":5}}'));

        $info = YandexDisk::create(self::TOKEN, $http, new NoRetry())->info();

        self::assertNull($info->maxFileSize);
        self::assertNull($info->isPaid);
        self::assertSame(['downloads' => 'disk:/D/'], $info->systemFolders);
    }

    public function test_works_with_files_through_resources(): void
    {
        $http = new FakeHttpClient(
            new Response(200, [], '{"path":"disk:/a.txt","type":"file","name":"a.txt","created":"2026-12-08T22:48:12+00:00","modified":"2026-12-08T22:48:12+00:00","size":18}'),
            new Response(204),
        );
        $disk = YandexDisk::create(self::TOKEN, $http, new NoRetry());

        self::assertSame(18, $disk->resources()->get('/a.txt')->size);
        $disk->resources()->delete('/a.txt');

        self::assertSame('DELETE', $http->lastRequest()->getMethod());
        self::assertSame('OAuth ' . self::TOKEN, $http->lastRequest()->getHeaderLine('Authorization'));
    }

    public function test_uploads_and_downloads_through_transfers(): void
    {
        $http = new FakeHttpClient(
            new Response(200, [], '{"href":"https://uploader1.disk.yandex.net/upload-target/x","method":"PUT"}'),
            new Response(201),
            new Response(200, [], '{"href":"https://downloader.disk.yandex.ru/disk/x","method":"GET"}'),
            new Response(200, [], 'hello'),
        );
        $transfers = YandexDisk::create(self::TOKEN, $http, new NoRetry())->transfers();
        $file = fopen('php://temp', 'w+b');
        self::assertIsResource($file);
        fwrite($file, 'hello');
        rewind($file);

        self::assertSame(UploadStatus::Stored, $transfers->upload('/a.txt', $file));
        self::assertSame('hello', (string) $transfers->download('/a.txt'));
        self::assertFalse($http->sent[1]['request']->hasHeader('Authorization'));
        self::assertFalse($http->sent[3]['request']->hasHeader('Authorization'));
    }

    public function test_anonymous_access_never_sends_a_token(): void
    {
        $http = new FakeHttpClient(
            new Response(200, [], '{"path":"/","type":"file","name":"a.txt"}'),
            new Response(200, [], '{"href":"https://downloader.disk.yandex.ru/disk/public/x","method":"GET"}'),
            new Response(302, ['Location' => 'https://mds.storage.yandex.net/get/x']),
            new Response(200, [], 'public'),
        );
        $public = YandexDisk::anonymous($http, new NoRetry());

        self::assertSame('a.txt', $public->get('https://yadi.sk/d/AaaBbb1122Ccc')->name);
        self::assertSame('public', (string) $public->download('https://yadi.sk/d/AaaBbb1122Ccc'));
        self::assertCount(4, $http->sent);
        foreach ($http->sent as $sent) {
            self::assertFalse($sent['request']->hasHeader('Authorization'));
        }
    }

    public function test_offers_the_trash_publications_and_public_resources(): void
    {
        $http = new FakeHttpClient(
            new Response(200, [], '{"_embedded":{"items":[],"total":0}}'),
            new Response(200, [], '{"items":[],"limit":100,"offset":0}'),
            new Response(200, [], '{"path":"/","type":"dir","name":"shared"}'),
        );
        $disk = YandexDisk::create(self::TOKEN, $http, new NoRetry());

        self::assertSame([], [...$disk->trash()->list()]);
        self::assertSame([], [...$disk->publications()->list()]);
        self::assertSame('shared', $disk->publicResources()->get('https://yadi.sk/d/AaaBbb1122Ccc')->name);
        self::assertSame('/v1/disk/trash/resources', $http->sent[0]['request']->getUri()->getPath());
        self::assertSame('/v1/disk/resources/public', $http->sent[1]['request']->getUri()->getPath());
        self::assertSame('OAuth ' . self::TOKEN, $http->lastRequest()->getHeaderLine('Authorization'));
    }

    public function test_reads_an_operation_status(): void
    {
        $http = new FakeHttpClient(new Response(200, [], '{"status":"failed"}'));

        $status = YandexDisk::create(self::TOKEN, $http, new NoRetry())->operations()->status('https://cloud-api.yandex.net/v1/disk/operations/1');

        self::assertSame('failed', $status->value);
    }

    public function test_an_operation_timeout_of_zero_looks_once(): void
    {
        $http = new FakeHttpClient(new Response(200, [], '{"status":"in-progress"}'));

        $this->expectException(OperationTimedOut::class);

        YandexDisk::create(self::TOKEN, $http, new NoRetry(), operationTimeout: 0.0)->operations()->wait('https://cloud-api.yandex.net/v1/disk/operations/1');
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function bad_timeouts(): iterable
    {
        yield 'negative' => [-1.0];
        yield 'infinite' => [\INF];
        yield 'not a number' => [\NAN];
    }

    #[DataProvider('bad_timeouts')]
    public function test_refuses_a_bad_operation_timeout(float $timeout): void
    {
        $this->expectException(InvalidValue::class);

        YandexDisk::create(self::TOKEN, new FakeHttpClient(), new NoRetry(), operationTimeout: $timeout);
    }

    public function test_another_token_keeps_the_operation_timeout(): void
    {
        $http = new FakeHttpClient(new Response(200, [], '{"status":"in-progress"}'));

        $this->expectException(OperationTimedOut::class);

        YandexDisk::create(self::TOKEN, $http, new NoRetry(), operationTimeout: 0.0)
            ->withToken('y0_another_token_value_0123456789')
            ->operations()
            ->wait('https://cloud-api.yandex.net/v1/disk/operations/1');
    }

    private function fixture(): string
    {
        return (string) file_get_contents(__DIR__ . '/../Fixtures/disk/disk.json');
    }
}
