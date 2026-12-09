<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Disk\Infrastructure;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Voyanara\YandexDisk\Disk\Domain\UploadStatus;
use Voyanara\YandexDisk\Disk\Infrastructure\HttpOperations;
use Voyanara\YandexDisk\Disk\Infrastructure\HttpTransfers;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Application\NoRetry;
use Voyanara\YandexDisk\Shared\Domain\AccessToken;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ErrorMapper;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\TransferClient;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;
use Voyanara\YandexDisk\Tests\Support\ChunkOnlyStream;
use Voyanara\YandexDisk\Tests\Support\FakeHttpClient;
use Voyanara\YandexDisk\Tests\Support\SteppingTime;

/**
 * Upload and download in two steps: docs-official/spec/10-files.md. Reference: Polygon 06-upload-link.json,
 * 14-download-link.json (links on uploader…disk.yandex.net and downloader.disk.yandex.ru).
 */
final class HttpTransfersTest extends TestCase
{
    use AssertsNoSecretLeak;

    private const string UPLOAD_LINK = 'https://uploader811mbaeji.disk.yandex.net/upload-target/20261208T234812.secret';
    private const string DOWNLOAD_LINK = 'https://downloader.disk.yandex.ru/disk/0a9a5018/secret?uid=1';
    private const string OPERATION = 'https://cloud-api.yandex.net/v1/disk/operations?id=33ca7d03ab21ct41b4a40182e78d828a';

    public function test_uploads_in_two_steps(): void
    {
        $http = new FakeHttpClient($this->link(self::UPLOAD_LINK, 'PUT'), new Response(201));

        $status = $this->transfers($http)->upload('/backups/db.sql', new ChunkOnlyStream('dump'));

        self::assertSame(UploadStatus::Stored, $status);
        $linkRequest = $http->sent[0]['request'];
        self::assertSame('GET', $linkRequest->getMethod());
        self::assertSame('/v1/disk/resources/upload', $linkRequest->getUri()->getPath());
        self::assertSame('path=disk%3A%2Fbackups%2Fdb.sql&overwrite=false', $linkRequest->getUri()->getQuery());
        self::assertSame('OAuth y0_test_token', $linkRequest->getHeaderLine('Authorization'));
        self::assertSame(self::UPLOAD_LINK, (string) $http->lastRequest()->getUri());
        self::assertFalse($http->lastRequest()->hasHeader('Authorization'));
        self::assertSame('dump', $http->sent[1]['body']);
    }

    public function test_an_accepted_upload(): void
    {
        $http = new FakeHttpClient($this->link(self::UPLOAD_LINK, 'PUT'), new Response(202));

        self::assertSame(UploadStatus::Accepted, $this->transfers($http)->upload('/a', new ChunkOnlyStream('x'), overwrite: true));
        self::assertStringContainsString('overwrite=true', $http->sent[0]['request']->getUri()->getQuery());
    }

    public function test_uploads_from_a_resource(): void
    {
        $file = fopen('php://temp', 'w+b');
        self::assertIsResource($file);
        fwrite($file, 'from a file');
        rewind($file);
        $http = new FakeHttpClient($this->link(self::UPLOAD_LINK, 'PUT'), new Response(201));

        $this->transfers($http)->upload('/a', $file);

        self::assertSame('from a file', $http->sent[1]['body']);
        self::assertIsResource($file, 'The resource belongs to the caller and stays open.');
        rewind($file);
        self::assertSame('from a file', stream_get_contents($file));
        fclose($file);
    }

    public function test_uploads_from_a_pipe_chunked(): void
    {
        // A real pipe: fstat() reports size 0, the SDK must not send Content-Length: 0.
        $pipe = popen('printf "piped output"', 'r');
        self::assertIsResource($pipe);
        $http = new FakeHttpClient($this->link(self::UPLOAD_LINK, 'PUT'), new Response(201));

        try {
            $this->transfers($http)->upload('/dump.sql', $pipe);
        } finally {
            pclose($pipe);
        }

        self::assertSame('chunked', $http->lastRequest()->getHeaderLine('Transfer-Encoding'));
        self::assertFalse($http->lastRequest()->hasHeader('Content-Length'));
        self::assertSame('piped output', $http->sent[1]['body']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function not_streams(): iterable
    {
        yield 'string' => ['some content'];
        yield 'null' => [null];
        yield 'array' => [[]];
    }

    #[DataProvider('not_streams')]
    public function test_refuses_contents_that_are_not_a_stream(mixed $contents): void
    {
        $this->expectException(InvalidValue::class);

        // @phpstan-ignore argument.type (deliberately wrong)
        $this->transfers(new FakeHttpClient())->upload('/a', $contents);
    }

    public function test_refuses_a_write_only_resource(): void
    {
        // php://memory is always read-write, so a real file is opened for writing only.
        $name = (string) tempnam(sys_get_temp_dir(), 'yandex-disk-test-');
        $file = fopen($name, 'wb');
        self::assertIsResource($file);

        try {
            $this->expectException(InvalidValue::class);

            $this->transfers(new FakeHttpClient())->upload('/a', $file);
        } finally {
            @unlink($name);
        }
    }

    public function test_an_existing_file_stops_before_the_upload(): void
    {
        // Polygon 09-upload-link-conflict.json: the link request answers 409 for overwrite=false.
        $http = new FakeHttpClient(new Response(409, [], '{"error":"DiskResourceAlreadyExistsError"}'));

        try {
            $this->transfers($http)->upload('/a', new ChunkOnlyStream('x'));
            self::fail('Expected Conflict');
        } catch (Conflict) {
            self::assertCount(1, $http->sent);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bad_links(): iterable
    {
        yield 'no link' => ['{"method":"PUT"}'];
        yield 'link to another host' => ['{"href":"https://evil.example/upload","method":"PUT"}'];
        yield 'link to the api' => ['{"href":"https://cloud-api.yandex.net/v1/disk/resources","method":"PUT"}'];
    }

    #[DataProvider('bad_links')]
    public function test_refuses_an_unusable_link(string $answer): void
    {
        $http = new FakeHttpClient(new Response(200, [], $answer));

        try {
            $this->transfers($http)->upload('/a', new ChunkOnlyStream('x'));
            self::fail('Expected UnexpectedResponse');
        } catch (UnexpectedResponse $e) {
            self::assertCount(1, $http->sent);
            self::assertStringNotContainsString('evil', $e->getMessage());
        }
    }

    public function test_downloads_a_stream(): void
    {
        $http = new FakeHttpClient($this->link(self::DOWNLOAD_LINK, 'GET'), new Response(200, [], 'contents'));

        $body = $this->transfers($http)->download('/a.txt');

        self::assertSame('contents', (string) $body);
        self::assertSame('/v1/disk/resources/download', $http->sent[0]['request']->getUri()->getPath());
        self::assertSame('path=disk%3A%2Fa.txt', $http->sent[0]['request']->getUri()->getQuery());
        self::assertFalse($http->lastRequest()->hasHeader('Authorization'));
    }

    public function test_downloads_into_a_resource_in_chunks(): void
    {
        $content = str_repeat('0123456789abcdef', 10_000);
        $http = new FakeHttpClient($this->link(self::DOWNLOAD_LINK, 'GET'), new Response(200, [], new ChunkOnlyStream($content)));
        $target = fopen('php://temp', 'w+b');
        self::assertIsResource($target);

        $written = $this->transfers($http)->downloadTo('/big.bin', $target);

        rewind($target);
        self::assertSame(\strlen($content), $written);
        self::assertSame($content, stream_get_contents($target));
    }

    public function test_downloads_into_a_local_file(): void
    {
        $file = sys_get_temp_dir() . '/yandex-disk-test-' . bin2hex(random_bytes(4));
        $http = new FakeHttpClient($this->link(self::DOWNLOAD_LINK, 'GET'), new Response(200, [], 'saved'));

        try {
            self::assertSame(5, $this->transfers($http)->downloadTo('/a.txt', $file));
            self::assertSame('saved', file_get_contents($file));
        } finally {
            @unlink($file);
        }
    }

    public function test_a_failed_download_keeps_the_existing_file(): void
    {
        $dir = sys_get_temp_dir() . '/yandex-disk-test-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $file = $dir . '/backup.zip';
        file_put_contents($file, 'previous good copy');
        $broken = self::createStub(\Psr\Http\Message\StreamInterface::class);
        $broken->method('eof')->willReturn(false);
        $broken->method('read')->willThrowException(new RuntimeException('Connection reset for ' . self::DOWNLOAD_LINK));
        $http = new FakeHttpClient($this->link(self::DOWNLOAD_LINK, 'GET'), new Response(200, [], $broken));

        try {
            $this->transfers($http)->downloadTo('/a.txt', $file);
            self::fail('Expected TransportFailed');
        } catch (TransportFailed $e) {
            self::assertSame('previous good copy', file_get_contents($file));
            self::assertSame(['backup.zip'], array_values(array_diff((array) scandir($dir), ['.', '..'])), 'No partial file is left.');
            self::assertStringNotContainsString('secret', $e->getMessage());
            self::assertNull($e->getPrevious());
        } finally {
            @unlink($file);
            @rmdir($dir);
        }
    }

    public function test_replaces_an_existing_file_when_complete(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'yandex-disk-test-');
        file_put_contents($file, 'old');
        $http = new FakeHttpClient($this->link(self::DOWNLOAD_LINK, 'GET'), new Response(200, [], 'new contents'));

        try {
            self::assertSame(12, $this->transfers($http)->downloadTo('/a.txt', $file));
            self::assertSame('new contents', file_get_contents($file));
        } finally {
            @unlink($file);
        }
    }

    public function test_a_download_shorter_than_announced_fails(): void
    {
        $short = self::createStub(\Psr\Http\Message\StreamInterface::class);
        $short->method('getSize')->willReturn(100);
        $short->method('eof')->willReturnOnConsecutiveCalls(false, true);
        $short->method('read')->willReturn('only 20 bytes here..');
        $http = new FakeHttpClient($this->link(self::DOWNLOAD_LINK, 'GET'), new Response(200, [], $short));
        $target = fopen('php://temp', 'w+b');
        self::assertIsResource($target);

        $this->expectException(TransportFailed::class);

        $this->transfers($http)->downloadTo('/a.txt', $target);
    }

    public function test_an_empty_read_before_the_end_fails(): void
    {
        $stalled = self::createStub(\Psr\Http\Message\StreamInterface::class);
        $stalled->method('eof')->willReturn(false);
        $stalled->method('read')->willReturn('');
        $http = new FakeHttpClient($this->link(self::DOWNLOAD_LINK, 'GET'), new Response(200, [], $stalled));
        $target = fopen('php://temp', 'w+b');
        self::assertIsResource($target);

        $this->expectException(TransportFailed::class);

        $this->transfers($http)->downloadTo('/a.txt', $target);
    }

    public function test_reports_a_local_file_that_cannot_be_opened(): void
    {
        $http = new FakeHttpClient($this->link(self::DOWNLOAD_LINK, 'GET'), new Response(200, [], 'x'));

        $this->expectException(RuntimeException::class);

        $this->transfers($http)->downloadTo('/a.txt', sys_get_temp_dir() . '/no-such-dir-' . bin2hex(random_bytes(4)) . '/file');
    }

    public function test_reports_a_target_that_cannot_be_written(): void
    {
        $name = (string) tempnam(sys_get_temp_dir(), 'yandex-disk-test-');
        $target = fopen($name, 'rb');
        self::assertIsResource($target);
        @unlink($name);
        $http = new FakeHttpClient($this->link(self::DOWNLOAD_LINK, 'GET'), new Response(200, [], 'x'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot write');

        $this->transfers($http)->downloadTo('/a.txt', $target);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function bad_targets(): iterable
    {
        yield 'empty name' => [''];
        yield 'NUL byte' => ["a\0b"];
        yield 'array' => [[]];
        yield 'number' => [5];
    }

    #[DataProvider('bad_targets')]
    public function test_refuses_a_bad_target(mixed $target): void
    {
        $this->expectException(InvalidValue::class);

        // @phpstan-ignore argument.type (deliberately wrong)
        $this->transfers(new FakeHttpClient($this->link(self::DOWNLOAD_LINK, 'GET'), new Response(200, [], 'x')))->downloadTo('/a.txt', $target);
    }

    public function test_saves_a_file_from_the_internet_and_waits_for_it(): void
    {
        // spec/10-files.md, "Сохранение файла из интернета": POST /upload with url and path, always 202 and a Link.
        $http = new FakeHttpClient(
            $this->operation(202, self::OPERATION),
            $this->operation(200, null, 'in-progress'),
            $this->operation(200, null, 'success'),
        );

        $this->transfers($http)->uploadFromUrl('/photos/cat.png', 'https://example.com/cat.png?sig=secret');

        $request = $http->sent[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1/disk/resources/upload', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame(['url' => 'https://example.com/cat.png?sig=secret', 'path' => 'disk:/photos/cat.png'], $query);
        self::assertCount(3, $http->sent);
        self::assertSame(self::OPERATION, (string) $http->lastRequest()->getUri());
    }

    public function test_can_refuse_redirects_of_the_source(): void
    {
        $http = new FakeHttpClient($this->operation(202, self::OPERATION), $this->operation(200, null, 'success'));

        $this->transfers($http)->uploadFromUrl('/cat.png', 'http://example.com/cat.png', followRedirects: false);

        parse_str($http->sent[0]['request']->getUri()->getQuery(), $query);
        self::assertSame('true', $query['disable_redirects'] ?? null);
    }

    public function test_a_failed_download_by_the_disk_is_an_operation_failure_without_the_link(): void
    {
        $http = new FakeHttpClient($this->operation(202, self::OPERATION), $this->operation(200, null, 'failed'));

        try {
            $this->transfers($http)->uploadFromUrl('/cat.png', 'https://example.com/cat.png?sig=secret');
            self::fail('Expected OperationFailed');
        } catch (OperationFailed $e) {
            self::assertStringNotContainsString('secret', $e->getMessage());
            self::assertTraceHasNoSecret($e, 'sig=secret');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bad_source_urls(): iterable
    {
        yield 'empty' => [''];
        yield 'ftp' => ['ftp://example.com/a.png'];
        yield 'no scheme' => ['example.com/a.png'];
        yield 'no host' => ['https:///a.png'];
        yield 'space' => ['https://example.com/a b.png'];
        yield 'line break' => ["https://example.com/a.png\r\nX: y"];
        yield 'credentials' => ['https://user:pass@example.com/a.png'];
    }

    #[DataProvider('bad_source_urls')]
    public function test_refuses_a_bad_source_url_before_any_request(string $url): void
    {
        $http = new FakeHttpClient();

        try {
            $this->transfers($http)->uploadFromUrl('/a.png', $url);
            self::fail('Expected InvalidValue');
        } catch (InvalidValue $e) {
            self::assertStringNotContainsString('pass', $e->getMessage());
        }

        self::assertSame([], $http->sent);
    }

    private function operation(int $status, ?string $href, ?string $state = null): Response
    {
        $data = $state === null ? ['href' => $href, 'method' => 'GET', 'templated' => false] : ['status' => $state];

        return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
    }

    private function transfers(FakeHttpClient $http): HttpTransfers
    {
        $time = new SteppingTime();
        $factory = new Psr17Factory();
        $errors = new ErrorMapper($time);
        $api = new ApiClient($http, $factory, AccessToken::fromString('y0_test_token'), $errors);

        return new HttpTransfers(
            $api,
            new TransferClient($http, $factory, $errors, new NoRetry(), $time, $time),
            $factory,
            new HttpOperations($api, $time, $time),
        );
    }

    private function link(string $href, string $method): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(
            ['operation_id' => 'cbb77e87', 'href' => $href, 'method' => $method, 'templated' => false],
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES,
        ));
    }
}
