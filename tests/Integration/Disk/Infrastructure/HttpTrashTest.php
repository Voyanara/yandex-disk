<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Disk\Infrastructure;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Disk\Domain\TrashSort;
use Voyanara\YandexDisk\Disk\Infrastructure\HttpOperations;
use Voyanara\YandexDisk\Disk\Infrastructure\HttpTrash;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\AccessToken;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ErrorMapper;
use Voyanara\YandexDisk\Tests\Support\FakeHttpClient;
use Voyanara\YandexDisk\Tests\Support\SteppingTime;

/**
 * The Trash: docs-official/spec/20-publish-public-trash.md, "Корзина". Polygon 08.12.2026: "trash:/" accepted as the
 * root, items look like 25-trash-item.json, restoring a folder answers 202 (26-trash-restore.json).
 */
final class HttpTrashTest extends TestCase
{
    private const string OPERATION = 'https://cloud-api.yandex.net/v1/disk/operations/6b05865c';

    public function test_lists_the_trash(): void
    {
        $http = new FakeHttpClient($this->json(200, ['_embedded' => ['total' => 2, 'items' => [
            ['path' => 'trash:/dir-moved_372145299eaff98e52be8d24d9b869a12a59a210', 'origin_path' => 'disk:/probe/dir-moved', 'name' => 'dir-moved', 'type' => 'dir', 'deleted' => '2026-12-08T22:49:01+00:00'],
            ['path' => 'trash:/cat.png', 'origin_path' => 'disk:/foo/cat.png', 'name' => 'cat.png', 'type' => 'file', 'size' => 903337, 'md5' => '02bab05c02537e53dedd408261e0aadf', 'mime_type' => 'image/png', 'created' => '2014-07-16T13:07:45+04:00', 'modified' => '2014-07-16T13:07:45+04:00'],
        ]]]));

        $items = [...$this->trash($http)->list(sort: TrashSort::DeletedDescending)];

        self::assertCount(2, $items);
        [$folder, $file] = $items;
        self::assertSame('trash:/dir-moved_372145299eaff98e52be8d24d9b869a12a59a210', $folder->path->value);
        self::assertSame('disk:/probe/dir-moved', $folder->originPath);
        self::assertSame(ResourceType::Folder, $folder->type);
        self::assertSame('2026-12-08T22:49:01+00:00', $folder->deleted?->format(\DATE_ATOM));
        self::assertSame(903337, $file->size);
        self::assertSame('image/png', $file->mimeType);
        self::assertSame('02bab05c02537e53dedd408261e0aadf', $file->md5);
        self::assertSame('2014-07-16T13:07:45+04:00', $file->modified?->format(\DATE_ATOM));

        $query = $this->query($http);
        self::assertSame('trash:/', $query['path'] ?? null);
        self::assertSame('-deleted', $query['sort'] ?? null);
        self::assertSame('/v1/disk/trash/resources', $http->lastRequest()->getUri()->getPath());
    }

    public function test_an_empty_trash_lists_nothing(): void
    {
        self::assertSame([], [...$this->trash(new FakeHttpClient($this->json(200, ['type' => 'dir'])))->list()]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function broken_items(): iterable
    {
        yield 'not an object' => [['_embedded' => ['items' => ['x']]]];
        yield 'disk path' => [['_embedded' => ['items' => [['path' => 'disk:/a', 'type' => 'file', 'name' => 'a']]]]];
        yield 'unknown type' => [['_embedded' => ['items' => [['path' => 'trash:/a', 'type' => 'link', 'name' => 'a']]]]];
        yield 'items not a list' => [['_embedded' => ['items' => 'x']]];
    }

    /**
     * @param array<string, mixed> $answer
     */
    #[DataProvider('broken_items')]
    public function test_a_broken_listing_is_unexpected(array $answer): void
    {
        $this->expectException(UnexpectedResponse::class);

        [...$this->trash(new FakeHttpClient($this->json(200, $answer)))->list()];
    }

    public function test_refuses_a_bad_page_size_at_once(): void
    {
        $this->expectException(InvalidValue::class);

        $this->trash(new FakeHttpClient())->list(pageSize: 0);
    }

    public function test_restores_and_waits(): void
    {
        $http = new FakeHttpClient($this->json(202, ['href' => self::OPERATION, 'method' => 'GET']), $this->json(200, ['status' => 'success']));

        $this->trash($http)->restore('trash:/dir-moved_3721', name: 'dir-restored', overwrite: true);

        $request = $http->sent[0]['request'];
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('/v1/disk/trash/resources/restore', $request->getUri()->getPath());
        self::assertSame('path=trash%3A%2Fdir-moved_3721&name=dir-restored&overwrite=true', $request->getUri()->getQuery());
        self::assertSame(self::OPERATION, (string) $http->lastRequest()->getUri());
    }

    public function test_restores_a_file_at_once(): void
    {
        $http = new FakeHttpClient($this->json(201, ['href' => 'https://cloud-api.yandex.net/v1/disk/resources?path=disk%3A%2Fa', 'method' => 'GET']));

        $this->trash($http)->restore('/a_1');

        self::assertSame('path=trash%3A%2Fa_1&overwrite=false', $http->lastRequest()->getUri()->getQuery());
    }

    public function test_an_occupied_target_is_a_conflict(): void
    {
        $this->expectException(Conflict::class);

        $this->trash(new FakeHttpClient($this->json(409, ['error' => 'DiskResourceAlreadyExistsError'])))->restore('trash:/a_1');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bad_names(): iterable
    {
        yield 'empty' => [''];
        yield 'with a slash' => ['a/b'];
        yield 'dot dot' => ['..'];
        yield 'control character' => ["a\nb"];
    }

    #[DataProvider('bad_names')]
    public function test_refuses_a_bad_name_to_restore_under(string $name): void
    {
        $this->expectException(InvalidValue::class);

        $this->trash(new FakeHttpClient())->restore('trash:/a_1', name: $name);
    }

    public function test_deletes_one_item_for_good(): void
    {
        $http = new FakeHttpClient(new Response(204));

        $this->trash($http)->delete('trash:/a_1');

        self::assertSame('DELETE', $http->lastRequest()->getMethod());
        self::assertSame('path=trash%3A%2Fa_1', $http->lastRequest()->getUri()->getQuery());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function trash_roots(): iterable
    {
        yield 'trash:/' => ['trash:/'];
        yield '/' => ['/'];
        yield 'trash:' => ['trash:'];
    }

    #[DataProvider('trash_roots')]
    public function test_deleting_the_root_by_path_is_refused(string $root): void
    {
        // An empty path or the root clears the whole Trash (spec, trap 1): that needs clear().
        $http = new FakeHttpClient();

        try {
            $this->trash($http)->delete($root);
            self::fail('Expected InvalidValue');
        } catch (InvalidValue $e) {
            self::assertStringContainsString('clear()', $e->getMessage());
            self::assertCount(0, $http->sent);
        }
    }

    public function test_restoring_the_root_is_refused(): void
    {
        $this->expectException(InvalidValue::class);

        $this->trash(new FakeHttpClient())->restore('trash:/');
    }

    public function test_clears_the_whole_trash_and_waits(): void
    {
        // Polygon 32-operation-cleanup.json: emptying the Trash runs as an operation.
        $http = new FakeHttpClient($this->json(202, ['href' => self::OPERATION, 'method' => 'GET']), $this->json(200, ['status' => 'success']));

        $this->trash($http)->clear();

        $request = $http->sent[0]['request'];
        self::assertSame('DELETE', $request->getMethod());
        self::assertSame('', $request->getUri()->getQuery());
        self::assertCount(2, $http->sent);
    }

    private function trash(FakeHttpClient $http): HttpTrash
    {
        $time = new SteppingTime();
        $api = new ApiClient($http, new Psr17Factory(), AccessToken::fromString('y0_test_token'), new ErrorMapper($time));

        return new HttpTrash($api, new HttpOperations($api, $time, $time));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function query(FakeHttpClient $http): array
    {
        parse_str($http->lastRequest()->getUri()->getQuery(), $query);

        return $query;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function json(int $status, array $data): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, \JSON_THROW_ON_ERROR));
    }
}
