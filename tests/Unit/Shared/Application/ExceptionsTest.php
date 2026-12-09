<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Shared\Application;

use Nyholm\Psr7\Request;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiError;
use Voyanara\YandexDisk\Shared\Application\Exception\MessageText;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationTimedOut;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;

final class ExceptionsTest extends TestCase
{
    use AssertsNoSecretLeak;

    public function test_network_failure_of_an_api_call_drops_the_request_with_the_token(): void
    {
        // PSR-18 network exceptions carry the original request, Authorization header included.
        // The message imitates Symfony HttpClient, which puts the full URL with the query into it.
        $cause = $this->networkException('Failed to connect for "https://cloud-api.yandex.net/v1/disk/public/resources?public_key=PUBSECRET".', new Request('GET', 'https://cloud-api.yandex.net/v1/disk', ['Authorization' => 'OAuth TOKENSECRET']));

        $failure = TransportFailed::duringApiCall($cause, 'GET /v1/disk/public/resources', outcomeUnknown: false);

        self::assertNull($failure->getPrevious());
        self::assertNoSecretLeak($failure, 'TOKENSECRET');
        self::assertTraceHasNoSecret($failure, 'TOKENSECRET');
        self::assertStringNotContainsString('PUBSECRET', $failure->getMessage());
        self::assertStringContainsString('https://cloud-api.yandex.net/v1/disk/public/resources', $failure->getMessage());
        self::assertStringContainsString('GET /v1/disk/public/resources', $failure->getMessage());
        self::assertFalse($failure->isOutcomeUnknown());
    }

    public function test_network_failure_of_a_transfer_hides_the_link(): void
    {
        // Guzzle puts the full URI into ConnectException; the upload link works as a credential for 30 minutes.
        $cause = new RuntimeException('cURL error 7 for https://uploader1.disk.yandex.net/upload-target/SECRET?sign=SIG');

        $failure = TransportFailed::duringTransfer($cause, 'uploader1.disk.yandex.net', 'PUT upload', outcomeUnknown: true);

        self::assertNull($failure->getPrevious());
        self::assertTraceHasNoSecret($failure, 'SECRET');
        self::assertStringNotContainsString('SECRET', $failure->getMessage());
        self::assertStringContainsString('uploader1.disk.yandex.net', $failure->getMessage());
        self::assertStringContainsString('RuntimeException', $failure->getMessage());
        self::assertTrue($failure->isOutcomeUnknown());
        self::assertStringContainsString('may have been applied', $failure->getMessage());
    }

    public function test_anonymous_cause_class_does_not_leak_a_file_path(): void
    {
        $cause = new class ('x') extends RuntimeException {};

        $message = TransportFailed::duringTransfer($cause, 'uploader1.disk.yandex.net', 'PUT upload', false)->getMessage();

        self::assertStringNotContainsString("\0", $message);
        self::assertStringNotContainsString('.php', $message);
        self::assertStringContainsString('RuntimeException@anonymous', $message);
    }

    public function test_unexpected_responses_explain_what_was_wrong(): void
    {
        self::assertStringContainsString('not valid JSON', UnexpectedResponse::invalidJson('GET /v1/disk')->getMessage());
        self::assertStringContainsString('"path"', UnexpectedResponse::missingField('GET /v1/disk/resources', 'path')->getMessage());
        self::assertStringContainsString('HTTP 302', UnexpectedResponse::unexpectedStatus('GET /v1/disk', 302)->getMessage());
        self::assertStringContainsString('"weird"', UnexpectedResponse::unknownValue('GET /v1/disk/operations', 'status', 'weird')->getMessage());
    }

    public function test_unknown_value_in_the_message_is_cleaned(): void
    {
        $message = UnexpectedResponse::unknownValue('GET x', 'status', "a\nb" . str_repeat('c', 500))->getMessage();

        self::assertStringNotContainsString("\n", $message);
        self::assertLessThan(300, mb_strlen($message));
    }

    public function test_api_error_message_drops_queries_of_urls_in_the_server_text(): void
    {
        $failure = new ApiError(400, 'BadRequest', 'Bad link https://downloader.disk.yandex.ru/disk/abc?sign=SIGNSECRET&uid=1 given', null, [], 'GET /v1/disk');

        self::assertStringNotContainsString('SIGNSECRET', $failure->getMessage());
        self::assertStringContainsString('https://downloader.disk.yandex.ru/disk/abc', $failure->getMessage());
    }

    public function test_api_error_message_drops_queries_of_urls_in_the_localised_text(): void
    {
        $failure = new ApiError(400, null, null, 'См. https://disk.yandex.ru/d/x?public_key=PUBSECRET', [], 'GET /v1/disk');

        self::assertStringNotContainsString('PUBSECRET', $failure->getMessage());
    }

    public function test_message_text_removes_invisible_and_bidi_characters(): void
    {
        // U+202E reverses text in logs ("Trojan Source"), U+009B is a C1 escape, U+200B and U+FEFF are invisible.
        $cleaned = MessageText::clean("x\u{202E}gpj.exe\u{9B}31m\u{200B}y\u{FEFF}z", 100);

        foreach (["\u{202E}", "\u{9B}", "\u{200B}", "\u{FEFF}"] as $character) {
            self::assertStringNotContainsString($character, $cleaned);
        }
    }

    public function test_failed_operation_keeps_its_link(): void
    {
        $href = 'https://cloud-api.yandex.net/v1/disk/operations/b3d176bf';

        $failure = new OperationFailed($href, 'POST /v1/disk/resources/copy');

        self::assertSame($href, $failure->operationHref);
        self::assertStringContainsString('POST /v1/disk/resources/copy', $failure->getMessage());
    }

    public function test_timed_out_operation_can_be_resumed(): void
    {
        $href = 'https://cloud-api.yandex.net/v1/disk/operations/b3d176bf';

        $failure = new OperationTimedOut($href, 'DELETE /v1/disk/resources', 600.0);

        self::assertSame($href, $failure->operationHref);
        self::assertSame(600.0, $failure->waitedSeconds);
        self::assertStringContainsString('still running', $failure->getMessage());
    }

    private function networkException(string $message, RequestInterface $request): NetworkExceptionInterface
    {
        return new class ($message, $request) extends RuntimeException implements NetworkExceptionInterface {
            public function __construct(string $message, private readonly RequestInterface $request)
            {
                parent::__construct($message);
            }

            public function getRequest(): RequestInterface
            {
                return $this->request;
            }
        };
    }
}
