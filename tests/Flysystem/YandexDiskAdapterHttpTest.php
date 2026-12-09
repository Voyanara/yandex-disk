<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Flysystem;

use League\Flysystem\Config;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToWriteFile;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Flysystem\YandexDiskAdapter;
use Voyanara\YandexDisk\Shared\Application\NoRetry;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;
use Voyanara\YandexDisk\Tests\Support\FakeHttpClient;
use Voyanara\YandexDisk\Tests\Support\RecordingSleeper;
use Voyanara\YandexDisk\YandexDisk;

/**
 * The adapter on the HTTP SDK: what the real API answers and InMemoryDisk does not show.
 */
final class YandexDiskAdapterHttpTest extends TestCase
{
    use AssertsNoSecretLeak;

    private const string TOKEN = 'y0_AgAAAAAAtestTOKENvalue0123456789abcdef';
    private const string UPLOAD_LINK = 'https://uploader811mbaeji.disk.yandex.net/upload-target/20261208T234812.secretUPLOAD';
    private const string DOWNLOAD_LINK = 'https://downloader.disk.yandex.ru/disk/0a9a5018/secretDOWNLOAD?uid=1';

    public function test_builds_listed_paths_from_the_request_not_from_the_answer(): void
    {
        // For a token limited to the application folder the API answers "disk:/Приложения/<app>/…" for "app:/…".
        $http = new FakeHttpClient(
            $this->page([$this->item('disk:/Приложения/MyApp/docs/sub', 'sub', 'dir'), $this->item('disk:/Приложения/MyApp/docs/a.txt', 'a.txt', 'file')]),
            $this->page([$this->item('disk:/Приложения/MyApp/docs/sub/b.txt', 'b.txt', 'file')]),
        );

        $paths = array_map(static fn(StorageAttributes $item): string => $item->path(), [...$this->adapter($http)->listContents('docs', true)]);

        self::assertSame(['docs/sub', 'docs/sub/b.txt', 'docs/a.txt'], $paths);
        self::assertSame(['app:/docs', 'app:/docs/sub'], array_map(fn(array $query): mixed => $query['path'] ?? null, $this->queries($http)));
    }

    public function test_deletes_for_good_by_default(): void
    {
        $http = new FakeHttpClient($this->json(200, $this->item('disk:/Приложения/MyApp/a.txt', 'a.txt', 'file')), new Response(204), new Response(204));

        $this->adapter($http)->delete('a.txt');
        $this->adapter($http)->deleteDirectory('d');

        self::assertSame([['GET', 'app:/a.txt', null], ['DELETE', 'app:/a.txt', 'true'], ['DELETE', 'app:/d', 'true']], $this->deletes($http));
        self::assertSame(md5('abc'), $this->queries($http)[1]['md5'] ?? null);
    }

    public function test_deletes_to_the_trash_when_asked(): void
    {
        $http = new FakeHttpClient($this->json(200, $this->item('disk:/Приложения/MyApp/a.txt', 'a.txt', 'file')), new Response(204), new Response(204));
        $disk = YandexDisk::create(self::TOKEN, $http, new NoRetry());
        $adapter = new YandexDiskAdapter($disk->resources(), $disk->transfers(), trash: true);

        $adapter->delete('a.txt');
        $adapter->deleteDirectory('d');

        self::assertSame([['GET', 'app:/a.txt', null], ['DELETE', 'app:/a.txt', 'false'], ['DELETE', 'app:/d', 'false']], $this->deletes($http));
    }

    public function test_deleting_a_missing_file_does_nothing(): void
    {
        $http = new FakeHttpClient($this->json(404, ['error' => 'DiskNotFoundError', 'description' => 'Resource not found.']));

        $this->adapter($http)->delete('a.txt');

        self::assertCount(1, $http->sent);
    }

    public function test_waits_for_an_accepted_upload(): void
    {
        $sleeper = new RecordingSleeper();
        $http = new FakeHttpClient(
            $this->link(self::UPLOAD_LINK, 'PUT'),
            new Response(202),
            $this->json(404, ['error' => 'DiskNotFoundError']),
            $this->json(200, $this->item('disk:/Приложения/MyApp/a.txt', 'a.txt', 'file')),
        );
        $disk = YandexDisk::create(self::TOKEN, $http, new NoRetry());

        new YandexDiskAdapter($disk->resources(), $disk->transfers(), sleeper: $sleeper)->write('a.txt', 'contents', new Config());

        self::assertSame([0.5], $sleeper->pauses);
        self::assertSame('contents', $http->sent[1]['body']);
    }

    public function test_a_failed_upload_does_not_leak_the_token_or_the_link(): void
    {
        $http = FakeHttpClient::forgetful($this->link(self::UPLOAD_LINK, 'PUT'), $this->json(507, ['error' => 'DiskStorageQuotaExhaustedError', 'description' => 'Not enough free space.']));

        try {
            $this->adapter($http)->write('a.txt', 'contents', new Config());
            self::fail('Expected UnableToWriteFile');
        } catch (UnableToWriteFile $e) {
            $this->assertNoLeak($e);
        }
    }

    public function test_a_failed_download_does_not_leak_the_token_or_the_link(): void
    {
        $http = FakeHttpClient::forgetful(
            $this->json(200, $this->item('disk:/Приложения/MyApp/a.txt', 'a.txt', 'file')),
            $this->link(self::DOWNLOAD_LINK, 'GET'),
            $this->json(404, ['error' => 'DiskNotFoundError']),
        );

        try {
            $this->adapter($http)->readStream('a.txt');
            self::fail('Expected UnableToReadFile');
        } catch (UnableToReadFile $e) {
            $this->assertNoLeak($e);
        }
    }

    private function assertNoLeak(\Throwable $e): void
    {
        foreach ([self::TOKEN, 'secretUPLOAD', 'secretDOWNLOAD'] as $secret) {
            self::assertNoSecretLeak($e, $secret);
            for ($cause = $e; $cause instanceof \Throwable; $cause = $cause->getPrevious()) {
                self::assertTraceHasNoSecret($cause, $secret);
            }
        }
    }

    private function adapter(FakeHttpClient $http): YandexDiskAdapter
    {
        $disk = YandexDisk::create(self::TOKEN, $http, new NoRetry());

        return new YandexDiskAdapter($disk->resources(), $disk->transfers(), sleeper: new RecordingSleeper());
    }

    /**
     * @return list<array{string, mixed, mixed}> method, path and "permanently" of every request sent
     */
    private function deletes(FakeHttpClient $http): array
    {
        return array_map(static function (array $sent): array {
            parse_str($sent['request']->getUri()->getQuery(), $query);

            return [$sent['request']->getMethod(), $query['path'] ?? null, $query['permanently'] ?? null];
        }, $http->sent);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function queries(FakeHttpClient $http): array
    {
        return array_map(static function (array $sent): array {
            parse_str($sent['request']->getUri()->getQuery(), $query);

            return $query;
        }, $http->sent);
    }

    /**
     * @return array<string, mixed>
     */
    private function item(string $path, string $name, string $type): array
    {
        return ['path' => $path, 'type' => $type, 'name' => $name, 'created' => '2026-12-08T22:48:12+00:00', 'modified' => '2026-12-08T22:48:12+00:00']
            + ($type === 'file' ? ['size' => 3, 'mime_type' => 'text/plain', 'md5' => md5('abc')] : []);
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function page(array $items): Response
    {
        return $this->json(200, ['_embedded' => ['items' => $items, 'total' => \count($items), 'limit' => 100, 'offset' => 0]]);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function json(int $status, array $data): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    }

    private function link(string $href, string $method): Response
    {
        return $this->json(200, ['operation_id' => 'cbb77e87', 'href' => $href, 'method' => $method, 'templated' => false]);
    }
}
