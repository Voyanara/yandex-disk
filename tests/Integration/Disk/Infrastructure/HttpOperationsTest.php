<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Disk\Infrastructure;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\OperationStatus;
use Voyanara\YandexDisk\Disk\Infrastructure\HttpOperations;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationTimedOut;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\AccessToken;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ErrorMapper;
use Voyanara\YandexDisk\Tests\Support\FakeHttpClient;
use Voyanara\YandexDisk\Tests\Support\SteppingTime;

/**
 * Operation status: docs-official/spec/10-files.md, "Статус операции" (success, failed, in-progress).
 * Links of both forms answer on the Polygon (08.12.2026); the SDK requests the href as given.
 */
final class HttpOperationsTest extends TestCase
{
    private const string HREF = 'https://cloud-api.yandex.net/v1/disk/operations/b3d176bfa0c2e3af60203a222f62eb85';

    private SteppingTime $time;

    protected function setUp(): void
    {
        $this->time = new SteppingTime();
    }

    public function test_reads_the_status(): void
    {
        $http = new FakeHttpClient($this->answer('in-progress'));

        self::assertSame(OperationStatus::InProgress, $this->operations($http)->status(self::HREF));
        self::assertSame(self::HREF, (string) $http->lastRequest()->getUri());
    }

    public function test_waits_until_success_with_growing_pauses(): void
    {
        $http = new FakeHttpClient(
            $this->answer('in-progress'),
            $this->answer('in-progress'),
            $this->answer('in-progress'),
            $this->answer('in-progress'),
            $this->answer('in-progress'),
            $this->answer('success'),
        );

        $this->operations($http)->wait(self::HREF);

        self::assertSame([0.5, 1.0, 2.0, 4.0, 5.0, 5.0], $this->time->pauses);
        self::assertCount(6, $http->sent);
    }

    public function test_a_failed_operation_throws(): void
    {
        try {
            $this->operations(new FakeHttpClient($this->answer('failed')))->waitFor(self::HREF, 'POST /v1/disk/resources/copy');
            self::fail('Expected OperationFailed');
        } catch (OperationFailed $e) {
            self::assertSame(self::HREF, $e->operationHref);
            self::assertStringContainsString('POST /v1/disk/resources/copy', $e->getMessage());
        }
    }

    public function test_gives_up_at_the_deadline_after_a_last_look(): void
    {
        $answers = array_fill(0, 20, $this->answer('in-progress'));
        $http = new FakeHttpClient(...$answers);

        try {
            $this->operations($http, timeout: 10.0)->wait(self::HREF);
            self::fail('Expected OperationTimedOut');
        } catch (OperationTimedOut $e) {
            self::assertSame(self::HREF, $e->operationHref);
            self::assertEqualsWithDelta(10.0, $e->waitedSeconds, 0.001);
        }

        // 0.5 + 1 + 2 + 4 = 7.5, then 2.5 to reach the deadline exactly, where the last status is read.
        self::assertSame([0.5, 1.0, 2.0, 4.0, 2.5], $this->time->pauses);
        self::assertCount(5, $http->sent);
    }

    public function test_without_time_to_wait_it_looks_once(): void
    {
        $http = new FakeHttpClient($this->answer('in-progress'));

        $this->expectException(OperationTimedOut::class);

        try {
            $this->operations($http, timeout: 0.0)->wait(self::HREF);
        } finally {
            self::assertSame([], $this->time->pauses);
            self::assertCount(1, $http->sent);
        }
    }

    public function test_an_unknown_status_is_unexpected(): void
    {
        $this->expectException(UnexpectedResponse::class);
        $this->expectExceptionMessage('"paused"');

        $this->operations(new FakeHttpClient($this->answer('paused')))->wait(self::HREF);
    }

    public function test_a_missing_status_is_unexpected(): void
    {
        $this->expectException(UnexpectedResponse::class);
        $this->expectExceptionMessage('"status"');

        $this->operations(new FakeHttpClient(new Response(200, [], '{}')))->wait(self::HREF);
    }

    public function test_a_status_of_another_type_is_unexpected(): void
    {
        $this->expectException(UnexpectedResponse::class);

        $this->operations(new FakeHttpClient(new Response(200, [], '{"status":["success"]}')))->wait(self::HREF);
    }

    public function test_an_unknown_operation_is_not_found(): void
    {
        $this->expectException(NotFound::class);

        $this->operations(new FakeHttpClient(new Response(404, [], '{"error":"OperationNotFoundError"}')))->wait(self::HREF);
    }

    public function test_refuses_a_link_outside_the_api(): void
    {
        $http = new FakeHttpClient();

        try {
            $this->operations($http)->wait('https://evil.example/v1/disk/operations/1');
            self::fail('Expected UnexpectedResponse');
        } catch (UnexpectedResponse) {
            self::assertSame([], $http->sent);
        }
    }

    private function operations(FakeHttpClient $http, float $timeout = 600.0): HttpOperations
    {
        $api = new ApiClient($http, new Psr17Factory(), AccessToken::fromString('y0_test_token'), new ErrorMapper($this->time));

        return new HttpOperations($api, $this->time, $this->time, $timeout);
    }

    private function answer(string $status): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], \sprintf('{"status":"%s"}', $status));
    }
}
