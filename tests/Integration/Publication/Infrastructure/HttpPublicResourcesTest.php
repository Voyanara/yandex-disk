<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Publication\Infrastructure;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\MediaType;
use Voyanara\YandexDisk\Disk\Domain\ResourceSort;
use Voyanara\YandexDisk\Disk\Infrastructure\HttpOperations;
use Voyanara\YandexDisk\Publication\Domain\PublicKey;
use Voyanara\YandexDisk\Publication\Domain\PublicResource;
use Voyanara\YandexDisk\Publication\Infrastructure\HttpPublicResources;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiError;
use Voyanara\YandexDisk\Shared\Application\Exception\Unauthorized;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Application\NoRetry;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ErrorMapper;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\TransferClient;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;
use Voyanara\YandexDisk\Tests\Support\FakeHttpClient;
use Voyanara\YandexDisk\Tests\Support\SteppingTime;

/**
 * Public resources without a token: docs-official/spec/20-publish-public-trash.md, "Чужие публичные ресурсы".
 * Polygon 08.12.2026: meta (29-public-meta-no-token.json), the download link and the file answered without the token.
 */
final class HttpPublicResourcesTest extends TestCase
{
    use AssertsNoSecretLeak;

    private const string LINK = 'https://yadi.sk/d/AaaBbb1122Ccc';

    public function test_reads_a_public_file_without_a_token(): void
    {
        $http = new FakeHttpClient($this->json(200, [
            'path' => '/', 'type' => 'file', 'name' => 'a.txt', 'created' => '2026-12-08T22:48:12+00:00',
            'modified' => '2026-12-08T22:48:12+00:00', 'size' => 18, 'mime_type' => 'text/plain', 'media_type' => 'document',
            'md5' => '808e601077b9f7a5663a516c637f6696', 'sha256' => '74b5524c27938072bfda889b898857eed52ac8bf977bdc5a0b26f6a28f511c08',
        ]));

        $file = $this->public($http)->get(self::LINK);

        self::assertSame('/', $file->path);
        self::assertSame('a.txt', $file->name);
        self::assertSame(18, $file->size);
        self::assertSame(MediaType::Document, $file->mediaType);
        self::assertSame('74b5524c27938072bfda889b898857eed52ac8bf977bdc5a0b26f6a28f511c08', $file->sha256);
        self::assertFalse($http->lastRequest()->hasHeader('Authorization'));
        parse_str($http->lastRequest()->getUri()->getQuery(), $query);
        self::assertSame(self::LINK, $query['public_key'] ?? null);
        self::assertArrayNotHasKey('path', $query);
    }

    public function test_reads_a_resource_inside_a_public_folder(): void
    {
        $http = new FakeHttpClient($this->json(200, ['path' => '/bar/photo.png', 'type' => 'file', 'name' => 'photo.png']));

        $file = $this->public($http)->get(PublicKey::fromString('HQsmHLoeyBlJf8Eu1jlmzuU+ZaLkjPkgcvmokRUCIo8='), 'bar/photo.png/');

        self::assertSame('/bar/photo.png', $file->path);
        parse_str($http->lastRequest()->getUri()->getQuery(), $query);
        self::assertSame('/bar/photo.png', $query['path'] ?? null);
        self::assertSame('HQsmHLoeyBlJf8Eu1jlmzuU+ZaLkjPkgcvmokRUCIo8=', $query['public_key'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function bad_addresses(): iterable
    {
        yield 'script link' => ['javascript:alert(1)', null];
        yield 'empty key' => ['', null];
        yield 'dot dot in the path' => [self::LINK, '../secret'];
        yield 'empty name in the path' => [self::LINK, 'a//b'];
    }

    #[DataProvider('bad_addresses')]
    public function test_refuses_a_bad_key_or_path(string $key, ?string $path): void
    {
        $this->expectException(InvalidValue::class);

        $this->public(new FakeHttpClient())->get($key, $path);
    }

    public function test_lists_a_public_folder(): void
    {
        // The example answer of public.md: paths are relative to the published folder.
        $http = new FakeHttpClient($this->json(200, ['path' => '/', 'type' => 'dir', 'name' => 'foo', '_embedded' => ['total' => 2, 'items' => [
            ['name' => 'bar-1', 'path' => '/bar-1', 'type' => 'dir', 'created' => '2014-05-22T14:30:16+04:00', 'modified' => '2014-05-22T14:30:16+04:00'],
            ['name' => 'photo.png', 'path' => '/photo.png', 'type' => 'file', 'size' => 29293, 'mime_type' => 'image/png'],
        ]]]));

        $items = [...$this->public($http)->list(self::LINK, sort: ResourceSort::Name)];

        self::assertSame(['/bar-1', '/photo.png'], array_map(static fn(PublicResource $item): string => $item->path, $items));
        parse_str($http->lastRequest()->getUri()->getQuery(), $query);
        self::assertSame('name', $query['sort'] ?? null);
        self::assertSame('0', $query['offset'] ?? null);
    }

    public function test_a_public_file_lists_nothing(): void
    {
        self::assertSame([], [...$this->public(new FakeHttpClient($this->json(200, ['path' => '/', 'type' => 'file', 'name' => 'a'])))->list(self::LINK)]);
    }

    public function test_refuses_a_bad_page_size_at_once(): void
    {
        $this->expectException(InvalidValue::class);

        $this->public(new FakeHttpClient())->list(self::LINK, pageSize: 0);
    }

    public function test_a_broken_item_is_unexpected(): void
    {
        $this->expectException(UnexpectedResponse::class);

        [...$this->public(new FakeHttpClient($this->json(200, ['_embedded' => ['items' => [['path' => 'bar', 'type' => 'dir', 'name' => 'bar']]]])))->list(self::LINK)];
    }

    public function test_a_broken_answer_is_unexpected(): void
    {
        $this->expectException(UnexpectedResponse::class);

        $this->public(new FakeHttpClient($this->json(200, ['path' => '/', 'type' => 'link', 'name' => 'a'])))->get(self::LINK);
    }

    public function test_downloads_without_a_token(): void
    {
        $http = new FakeHttpClient(
            $this->json(200, ['href' => 'https://downloader.disk.yandex.ru/disk/public/x?uid=0', 'method' => 'GET']),
            new Response(302, ['Location' => 'https://mds.storage.yandex.net/get/x']),
            new Response(200, [], 'public bytes'),
        );

        $body = $this->public($http)->download(self::LINK, '/bar/photo.png');

        self::assertSame('public bytes', (string) $body);
        self::assertSame('/v1/disk/public/resources/download', $http->sent[0]['request']->getUri()->getPath());
        foreach ($http->sent as $sent) {
            self::assertFalse($sent['request']->hasHeader('Authorization'));
        }
    }

    public function test_downloads_into_a_resource(): void
    {
        $http = new FakeHttpClient(
            $this->json(200, ['href' => 'https://downloader.disk.yandex.ru/disk/public/x', 'method' => 'GET']),
            new Response(200, [], 'public bytes'),
        );
        $target = fopen('php://temp', 'w+b');
        self::assertIsResource($target);

        self::assertSame(12, $this->public($http)->downloadTo(self::LINK, null, $target));
        rewind($target);
        self::assertSame('public bytes', stream_get_contents($target));
    }

    public function test_downloading_with_a_bad_key_sends_nothing(): void
    {
        $http = new FakeHttpClient();

        try {
            $this->public($http)->downloadTo('', null, 'php://memory');
            self::fail('Expected InvalidValue');
        } catch (InvalidValue) {
            self::assertCount(0, $http->sent);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bad_download_links(): iterable
    {
        yield 'no link' => ['{"method":"GET"}'];
        yield 'foreign link' => ['{"href":"https://evil.example/x","method":"GET"}'];
    }

    #[DataProvider('bad_download_links')]
    public function test_refuses_an_unusable_download_link(string $answer): void
    {
        $http = new FakeHttpClient(new Response(200, [], $answer));

        $this->expectException(UnexpectedResponse::class);

        $this->public($http)->download(self::LINK);
    }

    public function test_a_failed_download_is_an_error(): void
    {
        $http = new FakeHttpClient($this->json(200, ['href' => 'https://downloader.disk.yandex.ru/disk/public/x']), new Response(403));

        $this->expectException(ApiError::class);

        $this->public($http)->download(self::LINK);
    }

    /**
     * @return iterable<string, array{\Closure(HttpPublicResources, string): mixed}>
     */
    public static function calls_with_a_key(): iterable
    {
        yield 'get' => [static fn(HttpPublicResources $public, string $key): mixed => $public->get($key)];
        yield 'list' => [static fn(HttpPublicResources $public, string $key): mixed => [...$public->list($key)]];
        yield 'download' => [static fn(HttpPublicResources $public, string $key): mixed => $public->download($key)];
        yield 'downloadTo' => [static fn(HttpPublicResources $public, string $key): mixed => $public->downloadTo($key, null, self::memory())];
    }

    /**
     * @param \Closure(HttpPublicResources, string): mixed $call
     */
    #[DataProvider('calls_with_a_key')]
    public function test_the_key_stays_out_of_traces(\Closure $call): void
    {
        // The key gives access to the resource: an error page or Sentry must not show it.
        $http = FakeHttpClient::forgetful(new Response(200, [], '{"path":"/","type":"link","name":"a","_embedded":{"items":[{"path":"/x","type":"link","name":"x"}]},"href":"https://evil.example/x"}'));

        try {
            $call($this->public($http), 'https://yadi.sk/d/KEYSECRET42');
            self::fail('Expected UnexpectedResponse');
        } catch (UnexpectedResponse $e) {
            self::assertTraceHasNoSecret($e, 'KEYSECRET42');
        }
    }

    /**
     * @return resource
     */
    private static function memory(): mixed
    {
        $memory = fopen('php://temp', 'w+b');
        self::assertIsResource($memory);

        return $memory;
    }

    public function test_saves_to_the_disk_at_once(): void
    {
        // spec/20-publish-public-trash.md, "Сохранение публичного файла": 201 and a Link to the saved file.
        $http = new FakeHttpClient($this->json(201, ['href' => 'https://cloud-api.yandex.net/v1/disk/resources?path=disk%3A%2FDownloads%2Fphoto.png', 'method' => 'GET', 'templated' => false]));

        $this->public($http)->saveToDisk(self::LINK, '/bar/photo.png', 'копия.png', 'disk:/Сохранённое');

        $request = $http->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('/v1/disk/public/resources/save-to-disk', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame(['public_key' => self::LINK, 'path' => '/bar/photo.png', 'name' => 'копия.png', 'save_path' => 'disk:/Сохранённое'], $query);
        self::assertCount(1, $http->sent);
    }

    public function test_saves_to_the_disk_and_waits_for_the_operation(): void
    {
        $http = new FakeHttpClient(
            $this->json(202, ['href' => 'https://cloud-api.yandex.net/v1/disk/operations/33ca7d03', 'method' => 'GET', 'templated' => false]),
            $this->json(200, ['status' => 'success']),
        );

        $this->public($http)->saveToDisk(PublicKey::fromString(self::LINK));

        parse_str($http->sent[0]['request']->getUri()->getQuery(), $query);
        self::assertSame(['public_key' => self::LINK], $query);
        self::assertCount(2, $http->sent);
    }

    public function test_saves_into_a_folder_of_the_application(): void
    {
        // Live API, 09.12.2026: save_path "app:/…" gives 404, the real "disk:/Приложения/…" works.
        $http = new FakeHttpClient(
            $this->json(200, ['path' => 'disk:/Приложения/My App/inbox']),
            $this->json(201, ['href' => 'https://cloud-api.yandex.net/v1/disk/resources?path=x', 'method' => 'GET', 'templated' => false]),
        );

        $this->public($http)->saveToDisk(self::LINK, folder: 'app:/inbox');

        parse_str($http->sent[0]['request']->getUri()->getQuery(), $meta);
        parse_str($http->lastRequest()->getUri()->getQuery(), $query);
        self::assertSame('app:/inbox', $meta['path'] ?? null);
        self::assertSame('disk:/Приложения/My App/inbox', $query['save_path'] ?? null);
    }

    public function test_saving_without_a_token_is_unauthorized(): void
    {
        $this->expectException(Unauthorized::class);

        $this->public(new FakeHttpClient($this->json(401, ['error' => 'UnauthorizedError', 'description' => 'Unauthorized'])))->saveToDisk(self::LINK);
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function bad_names(): iterable
    {
        yield 'empty name' => ['', null];
        yield 'name with a slash' => ['a/b.png', null];
        yield 'name dot dot' => ['..', null];
        yield 'folder outside the disk' => [null, 'trash:/x'];
        yield 'folder with dot dot' => [null, '/a/../b'];
    }

    #[DataProvider('bad_names')]
    public function test_refuses_a_bad_name_or_folder_before_any_request(?string $name, ?string $folder): void
    {
        $http = new FakeHttpClient();

        try {
            $this->public($http)->saveToDisk(self::LINK, null, $name, $folder);
            self::fail('Expected InvalidValue');
        } catch (InvalidValue) {
        }

        self::assertSame([], $http->sent);
    }

    private function public(FakeHttpClient $http): HttpPublicResources
    {
        $time = new SteppingTime();
        $factory = new Psr17Factory();
        $errors = new ErrorMapper($time);
        $api = new ApiClient($http, $factory, null, $errors);

        return new HttpPublicResources(
            $api,
            new TransferClient($http, $factory, $errors, new NoRetry(), $time, $time),
            new HttpOperations($api, $time, $time)->settle(...),
        );
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function json(int $status, array $data): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
    }
}
