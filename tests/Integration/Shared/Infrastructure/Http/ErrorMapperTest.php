<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Shared\Infrastructure\Http;

use DateTimeImmutable;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiError;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\InsufficientStorage;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Shared\Application\Exception\RateLimitExceeded;
use Voyanara\YandexDisk\Shared\Application\Exception\Unauthorized;
use Voyanara\YandexDisk\Shared\Application\Exception\UploadLimitExceeded;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ErrorMapper;
use Voyanara\YandexDisk\Tests\Support\FrozenClock;

/**
 * Error bodies: docs-official/spec/00-general.md §5 (format, codes) and the Polygon run of 08.12.2026
 * (tests/Fixtures/errors, copied from docs-official/poligon-probe/out). Bodies for 413, 423, 429 and 507 are built
 * from the documented fields: the Polygon run did not trigger them.
 */
final class ErrorMapperTest extends TestCase
{
    private const string OPERATION = 'GET /v1/disk/resources';

    private ErrorMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new ErrorMapper(new FrozenClock(new DateTimeImmutable('2026-12-09 10:00:00 UTC')));
    }

    /**
     * @return iterable<string, array{int, string, class-string<ApiRequestFailed>, string}>
     */
    public static function documented_errors(): iterable
    {
        yield '401 from the documentation' => [401, '401-unauthorized', Unauthorized::class, 'UnauthorizedError'];
        yield '404 seen on the Polygon' => [404, '404-not-found', NotFound::class, 'DiskNotFoundError'];
        yield '409 folder exists (Polygon)' => [409, '409-path-points-to-existent-directory', Conflict::class, 'DiskPathPointsToExistentDirectoryError'];
        yield '409 parent missing (Polygon)' => [409, '409-path-doesnt-exist', Conflict::class, 'DiskPathDoesntExistsError'];
        yield '409 resource exists (Polygon)' => [409, '409-resource-already-exists', Conflict::class, 'DiskResourceAlreadyExistsError'];
    }

    /**
     * @param class-string<ApiRequestFailed> $class
     */
    #[DataProvider('documented_errors')]
    public function test_maps_a_documented_error_to_its_class(int $status, string $fixture, string $class, string $error): void
    {
        $failure = $this->mapper->toException($this->response($status, $this->fixture($fixture)), self::OPERATION);

        self::assertInstanceOf($class, $failure);
        self::assertSame($status, $failure->status);
        self::assertSame($error, $failure->error);
        self::assertNotNull($failure->description);
        self::assertNotNull($failure->apiMessage);
    }

    public function test_message_names_the_status_the_error_code_and_the_operation(): void
    {
        $failure = $this->mapper->toException($this->response(404, $this->fixture('404-not-found')), self::OPERATION);

        self::assertStringContainsString('HTTP 404', $failure->getMessage());
        self::assertStringContainsString('DiskNotFoundError', $failure->getMessage());
        self::assertStringContainsString('GET /v1/disk/resources', $failure->getMessage());
        self::assertStringContainsString('Resource not found', $failure->getMessage());
    }

    public function test_unauthorized_explains_how_to_get_a_new_token(): void
    {
        $failure = $this->mapper->toException($this->response(401, $this->fixture('401-unauthorized')), self::OPERATION);

        self::assertStringContainsString('revoked', $failure->getMessage());
    }

    public function test_maps_507_to_insufficient_storage(): void
    {
        $body = '{"error":"DiskNotEnoughSpaceError","description":"Insufficient storage.","message":"Недостаточно свободного места."}';

        self::assertInstanceOf(InsufficientStorage::class, $this->mapper->toException($this->response(507, $body), self::OPERATION));
    }

    public function test_maps_413_with_limit_details(): void
    {
        $body = '{"error":"UPLOAD_FILE_SIZE_LIMIT_EXCEEDED","description":"File too large","message":"Файл слишком большой.","reason":"UPLOAD_FILE_SIZE_LIMIT_EXCEEDED","limit":1073741824}';

        $failure = $this->mapper->toException($this->response(413, $body), 'PUT upload');

        self::assertInstanceOf(UploadLimitExceeded::class, $failure);
        self::assertSame('UPLOAD_FILE_SIZE_LIMIT_EXCEEDED', $failure->reason);
        self::assertSame(1073741824, $failure->limit);
    }

    public function test_maps_a_bare_413_of_the_uploader(): void
    {
        // The uploader answered "413 Request Entity Too Large" before the body on the Polygon (answer 17).
        $failure = $this->mapper->toException($this->response(413, ''), 'PUT upload');

        self::assertInstanceOf(UploadLimitExceeded::class, $failure);
        self::assertNull($failure->error);
        self::assertNull($failure->reason);
        self::assertNull($failure->limit);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function traffic_limit_bodies(): iterable
    {
        yield 'code in error' => ['{"error":"UPLOAD_TRAFFIC_LIMIT_EXCEEDED","description":"Upload limit","message":"Лимит загрузки."}'];
        yield 'code in reason' => ['{"error":"DiskUploadLimitError","description":"Upload limit","message":"Лимит.","reason":"UPLOAD_TRAFFIC_LIMIT_EXCEEDED","limit":10995116277760}'];
    }

    #[DataProvider('traffic_limit_bodies')]
    public function test_maps_423_with_the_traffic_limit_to_upload_limit_exceeded(string $body): void
    {
        self::assertInstanceOf(UploadLimitExceeded::class, $this->mapper->toException($this->response(423, $body), 'PUT upload'));
    }

    public function test_other_423_is_a_plain_api_error(): void
    {
        // "Ресурс заблокирован, возможно, над ним выполняется другая операция." — 00-general.md §5.
        $body = '{"error":"DiskResourceLockedError","description":"Resource is locked","message":"Ресурс заблокирован."}';

        $failure = $this->mapper->toException($this->response(423, $body), self::OPERATION);

        self::assertInstanceOf(ApiError::class, $failure);
        self::assertSame(423, $failure->status);
    }

    /**
     * @return iterable<string, array{array<string, string|list<string>>, int|null}>
     */
    public static function retry_after(): iterable
    {
        yield 'seconds' => [['Retry-After' => '30'], 30];
        yield 'HTTP date in the future' => [['Retry-After' => 'Wed, 09 Dec 2026 10:02:00 GMT'], 120];
        yield 'HTTP date in the past' => [['Retry-After' => 'Wed, 09 Dec 2026 09:00:00 GMT'], 0];
        yield 'no header' => [[], null];
        yield 'garbage' => [['Retry-After' => 'soon'], null];
        yield 'negative' => [['Retry-After' => '-5'], null];
        yield 'zero' => [['Retry-After' => '0'], 0];
        yield 'huge number is capped, not ignored' => [['Retry-After' => '9999999999'], 999_999_999];
        yield 'two headers: the first wins' => [['Retry-After' => ['30', '40']], 30];
        // RFC 9110 §10.2.3 and §5.6.7: IMF-fixdate is preferred, RFC 850 and asctime must also be accepted.
        yield 'RFC 850 date' => [['Retry-After' => 'Wednesday, 09-Dec-26 10:02:00 GMT'], 120];
        yield 'asctime date' => [['Retry-After' => 'Wed Dec  9 10:02:00 2026'], 120];
        // Lenient parsing would shift these by days (found by the review of 09.12.2026).
        yield 'wrong weekday' => [['Retry-After' => 'Mon, 09 Dec 2026 10:02:00 GMT'], null];
        yield 'day 32' => [['Retry-After' => 'Wed, 32 Dec 2026 10:02:00 GMT'], null];
        yield 'hour 25' => [['Retry-After' => 'Wed, 09 Dec 2026 25:02:00 GMT'], null];
        yield 'second 60' => [['Retry-After' => 'Wed, 09 Dec 2026 10:02:60 GMT'], null];
        yield 'lower-case names' => [['Retry-After' => 'wed, 09 dec 2026 10:02:00 GMT'], null];
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    #[DataProvider('retry_after')]
    public function test_reads_retry_after_of_429(array $headers, ?int $expected): void
    {
        $failure = $this->mapper->toException(new Response(429, $headers, '{"error":"TooManyRequestsError","description":"Too Many Requests","message":"Слишком много запросов."}'), self::OPERATION);

        self::assertInstanceOf(RateLimitExceeded::class, $failure);
        self::assertSame($expected, $failure->retryAfter);
    }

    public function test_keeps_retry_after_of_503(): void
    {
        // A GET gives up when Retry-After is above the ceiling of the retry policy; the hint must reach the caller.
        $failure = $this->mapper->toException(new Response(503, ['Retry-After' => '120'], ''), self::OPERATION);

        self::assertInstanceOf(ApiError::class, $failure);
        self::assertSame(120, $failure->retryAfter);
        self::assertStringContainsString('Retry after 120 s', $failure->getMessage());
    }

    public function test_rate_limit_message_says_when_to_retry(): void
    {
        $failure = $this->mapper->toException(new Response(429, ['Retry-After' => '30'], ''), self::OPERATION);

        self::assertStringContainsString('Retry after 30 s', $failure->getMessage());
    }

    public function test_upload_limit_message_points_to_the_account_limits(): void
    {
        $body = '{"error":"UPLOAD_FILE_SIZE_LIMIT_EXCEEDED","description":"File too large","message":"x","limit":1073741824}';

        $failure = $this->mapper->toException($this->response(413, $body), 'PUT upload');

        self::assertStringContainsString('max_file_size', $failure->getMessage());
        self::assertStringContainsString('1073741824', $failure->getMessage());
    }

    /**
     * @return iterable<string, array{string, int|null}>
     */
    public static function limits(): iterable
    {
        yield 'number' => ['1073741824', 1073741824];
        yield 'numeric string' => ['"1073741824"', 1073741824];
        yield 'integral float' => ['1.0e9', 1000000000];
        yield 'larger than PHP_INT_MAX' => ['99999999999999999999999', null];
        yield 'fraction' => ['1.5', null];
        yield 'negative' => ['-1', null];
    }

    #[DataProvider('limits')]
    public function test_reads_the_limit_in_several_shapes(string $json, ?int $expected): void
    {
        $failure = $this->mapper->toException($this->response(413, '{"error":"E","limit":' . $json . '}'), 'PUT upload');

        self::assertInstanceOf(UploadLimitExceeded::class, $failure);
        self::assertSame($expected, $failure->limit);
    }

    public function test_423_with_a_limit_is_an_upload_limit(): void
    {
        $body = '{"error":"SomeNewCode","description":"Limit","message":"x","limit":10995116277760}';

        self::assertInstanceOf(UploadLimitExceeded::class, $this->mapper->toException($this->response(423, $body), 'PUT upload'));
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function outcome_by_status(): iterable
    {
        yield '401: never applied' => [401, false];
        yield '413: never applied' => [413, false];
        yield '429: refused before processing' => [429, false];
        yield '507: never applied' => [507, false];
        yield '500: may be applied' => [500, true];
        yield '502: may be applied' => [502, true];
        yield '503: may be applied' => [503, true];
        yield '504: may be applied' => [504, true];
    }

    #[DataProvider('outcome_by_status')]
    public function test_outcome_is_unknown_only_for_server_failures(int $status, bool $unknown): void
    {
        $failure = $this->mapper->toException($this->response($status, ''), 'POST /v1/disk/resources/copy', outcomeUnknown: true);

        self::assertSame($unknown, $failure->isOutcomeUnknown());
        self::assertSame($unknown, str_contains($failure->getMessage(), 'may have been applied'));
    }

    public function test_exposes_the_operation_and_uses_the_status_as_code(): void
    {
        $failure = $this->mapper->toException($this->response(404, $this->fixture('404-not-found')), self::OPERATION);

        self::assertSame(self::OPERATION, $failure->operation);
        self::assertSame(404, $failure->getCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function empty_details(): iterable
    {
        yield 'blank fields' => ['{"error":"   ","description":"  ","message":"\n"}'];
        yield 'dots only' => ['{"description":"..."}'];
    }

    #[DataProvider('empty_details')]
    public function test_blank_details_read_as_missing(string $body): void
    {
        $failure = $this->mapper->toException($this->response(400, $body), self::OPERATION);

        self::assertNull($failure->error);
        self::assertStringContainsString('no details in the response', $failure->getMessage());
    }

    public function test_a_body_that_fails_to_read_does_not_hide_the_api_error(): void
    {
        $stream = self::createStub(StreamInterface::class);
        $stream->method('isReadable')->willReturn(true);
        $stream->method('isSeekable')->willReturn(false);
        $stream->method('eof')->willReturn(false);
        $stream->method('read')->willThrowException(new \RuntimeException('Transport error for https://x/?public_key=SECRET'));

        $failure = $this->mapper->toException(new Response(401, [], $stream), self::OPERATION);

        self::assertInstanceOf(Unauthorized::class, $failure);
        self::assertNull($failure->error);
    }

    public function test_an_unreadable_body_is_skipped(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('isReadable')->willReturn(false);
        $stream->expects(self::never())->method('read');

        self::assertInstanceOf(NotFound::class, $this->mapper->toException(new Response(404, [], $stream), self::OPERATION));
    }

    public function test_a_stalled_body_does_not_loop_forever(): void
    {
        // A socket after a read timeout: read() returns "" while eof() stays false.
        $eofCalls = 0;
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('isReadable')->willReturn(true);
        $stream->method('isSeekable')->willReturn(false);
        $stream->method('eof')->willReturnCallback(static function () use (&$eofCalls): bool {
            if (++$eofCalls > 1000) {
                throw new \LogicException('The mapper keeps reading a stalled stream.');
            }

            return false;
        });
        $stream->expects(self::once())->method('read')->willReturn('');

        self::assertInstanceOf(ApiError::class, $this->mapper->toException(new Response(502, [], $stream), self::OPERATION));
    }

    public function test_refuses_a_success_status(): void
    {
        $this->expectException(\LogicException::class);

        $this->mapper->toException($this->response(200, ''), self::OPERATION);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function bodies_without_details(): iterable
    {
        yield 'HTML from a balancer' => [502, '<html><body>Bad Gateway</body></html>'];
        yield 'empty' => [503, ''];
        yield 'JSON list instead of an object' => [400, '["error"]'];
        yield 'non-string fields' => [400, '{"error":123,"description":["x"],"message":null}'];
        yield 'too deep' => [400, str_repeat('{"a":', 40) . '1' . str_repeat('}', 40)];
    }

    #[DataProvider('bodies_without_details')]
    public function test_survives_a_body_without_usable_details(int $status, string $body): void
    {
        $failure = $this->mapper->toException($this->response($status, $body), self::OPERATION);

        self::assertInstanceOf(ApiError::class, $failure);
        self::assertSame($status, $failure->status);
        self::assertNull($failure->error);
        self::assertStringContainsString('HTTP ' . $status, $failure->getMessage());
        self::assertStringNotContainsString('<html>', $failure->getMessage());
    }

    public function test_reads_at_most_64_kib_of_the_body(): void
    {
        $body = '{"error":"X","description":"' . str_repeat('a', 2_000_000) . '"}';

        $failure = $this->mapper->toException($this->response(400, $body), self::OPERATION);

        self::assertNull($failure->error);
    }

    public function test_message_is_cleaned_and_shortened(): void
    {
        $body = json_encode(['error' => "Bad\nError", 'description' => "line1\r\nline2\x1b[31m" . str_repeat('x', 1000), 'message' => 'm'], \JSON_THROW_ON_ERROR);

        $message = $this->mapper->toException($this->response(400, $body), self::OPERATION)->getMessage();

        self::assertStringNotContainsString("\n", $message);
        self::assertStringNotContainsString("\x1b", $message);
        self::assertLessThan(500, mb_strlen($message));
    }

    public function test_personal_data_of_a_blocked_user_stays_out_of_the_message(): void
    {
        // Swagger model DiskUserBlocked (403 of GET /v1/disk): error fields plus uid and login.
        $body = '{"error":"DiskUserBlockedError","description":"User is blocked","message":"Пользователь заблокирован.","uid":123456,"login":"some.login"}';

        $failure = $this->mapper->toException($this->response(403, $body), 'GET /v1/disk');

        self::assertStringNotContainsString('some.login', $failure->getMessage());
        self::assertSame('some.login', $failure->payload['login'] ?? null);
    }

    public function test_keeps_whether_the_outcome_is_unknown(): void
    {
        $known = $this->mapper->toException($this->response(503, ''), 'POST /v1/disk/resources/copy');
        $unknown = $this->mapper->toException($this->response(503, ''), 'POST /v1/disk/resources/copy', outcomeUnknown: true);

        self::assertFalse($known->isOutcomeUnknown());
        self::assertTrue($unknown->isOutcomeUnknown());
        self::assertStringContainsString('may have been applied', $unknown->getMessage());
    }

    public function test_reads_a_body_that_was_already_read(): void
    {
        $response = $this->response(404, $this->fixture('404-not-found'));
        $response->getBody()->getContents();

        self::assertSame('DiskNotFoundError', $this->mapper->toException($response, self::OPERATION)->error);
    }

    private function response(int $status, string $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8'], $body);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(\dirname(__DIR__, 4) . '/Fixtures/errors/' . $name . '.json');
    }
}
