<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Disk\Infrastructure;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\DiskResource;
use Voyanara\YandexDisk\Disk\Domain\MediaType;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceSort;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Disk\Infrastructure\HttpOperations;
use Voyanara\YandexDisk\Disk\Infrastructure\HttpResources;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiError;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\AccessToken;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ErrorMapper;
use Voyanara\YandexDisk\Tests\Support\FakeHttpClient;
use Voyanara\YandexDisk\Tests\Support\SteppingTime;

/**
 * Files and folders: docs-official/spec/10-files.md (meta, create-folder, copy, move, delete), objects in
 * spec/90-objects.md. Reference answers: Polygon run of 08.12.2026 (docs-official/poligon-probe/out/).
 */
final class HttpResourcesTest extends TestCase
{
    private const string OPERATION = 'https://cloud-api.yandex.net/v1/disk/operations/d6e2c22ff6c7fd8e';

    private SteppingTime $time;

    protected function setUp(): void
    {
        $this->time = new SteppingTime();
    }

    public function test_reads_a_file(): void
    {
        $http = new FakeHttpClient($this->json(200, $this->fixture('file.json')));

        $file = $this->resources($http)->get('/probe/a.txt');

        self::assertSame('disk:/probe/a.txt', $file->path->value);
        self::assertSame(ResourceType::File, $file->type);
        self::assertSame('a.txt', $file->name);
        self::assertSame('2026-12-08T22:48:12+00:00', $file->created->format(\DATE_ATOM));
        self::assertSame('2026-12-08T22:48:12+00:00', $file->modified->format(\DATE_ATOM));
        self::assertSame(18, $file->size);
        self::assertSame('text/plain', $file->mimeType);
        self::assertSame(MediaType::Document, $file->mediaType);
        self::assertSame('808e601077b9f7a5663a516c637f6696', $file->md5);
        self::assertSame('74b5524c27938072bfda889b898857eed52ac8bf977bdc5a0b26f6a28f511c08', $file->sha256);
        self::assertSame(1796770093425372, $file->revision);
        self::assertStringStartsWith('112541589:', (string) $file->resourceId);
        self::assertFalse($file->isPublished);
        self::assertSame([], $file->customProperties);
    }

    public function test_asks_only_for_the_fields_it_reads(): void
    {
        // Without "fields" a file comes with ~10 preview links (5.7 KB) and a folder with 20 children.
        $http = new FakeHttpClient($this->json(200, $this->fixture('file.json')));

        $this->resources($http)->get('/probe/a.txt');

        parse_str($http->lastRequest()->getUri()->getQuery(), $query);
        self::assertSame('disk:/probe/a.txt', $query['path'] ?? null);
        self::assertSame(
            'name,path,type,created,modified,size,mime_type,media_type,md5,sha256,public_key,custom_properties,resource_id,revision',
            $query['fields'] ?? null,
        );
        self::assertSame('GET', $http->lastRequest()->getMethod());
        self::assertSame('/v1/disk/resources', $http->lastRequest()->getUri()->getPath());
    }

    public function test_reads_a_published_folder_with_attributes(): void
    {
        // The example answer of meta.md, without "_embedded".
        $http = new FakeHttpClient($this->json(200, [
            'public_key' => 'HQsmHLoeyBlJf8Eu1jlmzuU+ZaLkjPkgcvmokRUCIo8=',
            'name' => 'foo',
            'created' => '2014-04-21T14:54:42+04:00',
            'custom_properties' => ['foo' => '1', 'bar' => '2', 'nested' => ['x']],
            'modified' => '2014-04-22T10:32:49+04:00',
            'path' => 'disk:/foo',
            'type' => 'dir',
        ]));

        $folder = $this->resources($http)->get(Path::fromString('/foo'));

        self::assertTrue($folder->isFolder());
        self::assertTrue($folder->isPublished);
        self::assertSame(['foo' => '1', 'bar' => '2'], $folder->customProperties);
        self::assertSame('2014-04-21T14:54:42+04:00', $folder->created->format(\DATE_ATOM));
        self::assertNull($folder->size);
        self::assertNull($folder->mediaType);
    }

    public function test_keeps_the_path_the_api_gives_for_the_app_folder(): void
    {
        $http = new FakeHttpClient($this->json(200, $this->item('disk:/Приложения/Backup/db.sql', 'file')));

        self::assertSame('disk:/Приложения/Backup/db.sql', $this->resources($http)->get('app:/db.sql')->path->value);
        parse_str($http->lastRequest()->getUri()->getQuery(), $query);
        self::assertSame('app:/db.sql', $query['path'] ?? null);
    }

    public function test_reads_nanoseconds_as_microseconds(): void
    {
        $item = $this->item('disk:/a', 'file');
        $item['created'] = '2026-12-08T22:48:12.123456789Z';

        $resource = $this->resources(new FakeHttpClient($this->json(200, $item)))->get('/a');

        self::assertSame('2026-12-08T22:48:12.123456+00:00', $resource->created->format('Y-m-d\TH:i:s.uP'));
    }

    public function test_reads_seven_fractional_digits(): void
    {
        $item = $this->item('disk:/a', 'file');
        $item['created'] = '2026-12-08T22:48:12.1234567+03:00';

        $resource = $this->resources(new FakeHttpClient($this->json(200, $item)))->get('/a');

        self::assertSame('2026-12-08T22:48:12.123456+03:00', $resource->created->format('Y-m-d\TH:i:s.uP'));
    }

    public function test_more_than_nine_fractional_digits_are_unexpected(): void
    {
        $item = $this->item('disk:/a', 'file');
        $item['created'] = '2026-12-08T22:48:12.1234567890+03:00';

        $this->expectException(UnexpectedResponse::class);

        $this->resources(new FakeHttpClient($this->json(200, $item)))->get('/a');
    }

    public function test_reads_fractional_seconds(): void
    {
        $item = $this->item('disk:/a', 'file');
        $item['modified'] = '2026-12-08T22:48:12.123456+03:00';

        $resource = $this->resources(new FakeHttpClient($this->json(200, $item)))->get('/a');

        self::assertSame('2026-12-08T22:48:12.123456+03:00', $resource->modified->format('Y-m-d\TH:i:s.uP'));
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function broken_fields(): iterable
    {
        yield 'no path' => ['path', null];
        yield 'path of another kind' => ['path', 'trash:/a'];
        yield 'no type' => ['type', null];
        yield 'unknown type' => ['type', 'link'];
        yield 'no name' => ['name', null];
        yield 'empty name' => ['name', ''];
        yield 'no creation time' => ['created', null];
        yield 'broken creation time' => ['created', 'yesterday'];
        yield 'creation time as a number' => ['created', 1_700_000_000];
        yield 'no modification time' => ['modified', null];
        yield 'negative size' => ['size', -5];
    }

    #[DataProvider('broken_fields')]
    public function test_an_answer_without_a_usable_required_field_is_unexpected(string $field, mixed $value): void
    {
        $item = $this->item('disk:/a', 'file');
        if ($value === null) {
            unset($item[$field]);
        } else {
            $item[$field] = $value;
        }

        $this->expectException(UnexpectedResponse::class);

        $this->resources(new FakeHttpClient($this->json(200, $item)))->get('/a');
    }

    public function test_odd_optional_fields_read_as_empty(): void
    {
        $item = $this->item('disk:/a', 'file') + [
            'size' => '18', 'mime_type' => 5, 'media_type' => false, 'md5' => [], 'sha256' => null,
            'public_key' => '', 'custom_properties' => 'x', 'resource_id' => 7, 'revision' => 'r',
        ];

        $resource = $this->resources(new FakeHttpClient($this->json(200, $item)))->get('/a');

        self::assertNull($resource->size);
        self::assertNull($resource->mimeType);
        self::assertNull($resource->mediaType);
        self::assertNull($resource->md5);
        self::assertNull($resource->sha256);
        self::assertFalse($resource->isPublished);
        self::assertSame([], $resource->customProperties);
        self::assertNull($resource->resourceId);
        self::assertNull($resource->revision);
    }

    public function test_lists_a_folder_page_by_page(): void
    {
        $http = new FakeHttpClient(
            $this->page([$this->item('disk:/f/sub', 'dir'), $this->item('disk:/f/a.txt', 'file')], total: 3),
            $this->page([$this->item('disk:/f/b.txt', 'file')], total: 3),
        );

        $items = $this->resources($http)->list('/f', ResourceSort::NameDescending, pageSize: 2);
        self::assertSame([], $this->queries($http), 'Nothing is requested before the listing is read.');

        $names = array_map(static fn(DiskResource $item): string => $item->name, [...$items]);

        self::assertSame(['sub', 'a.txt', 'b.txt'], $names);
        [$first, $second] = $this->queries($http) + [[], []];
        self::assertCount(2, $this->queries($http));
        self::assertSame(['disk:/f', '2', '0', '-name'], [$first['path'] ?? null, $first['limit'] ?? null, $first['offset'] ?? null, $first['sort'] ?? null]);
        self::assertSame('2', $second['offset'] ?? null);
        $fields = $first['fields'] ?? null;
        self::assertIsString($fields);
        self::assertStringContainsString('_embedded.items.path', $fields);
        self::assertStringContainsString('_embedded.total', $fields);
    }

    /**
     * @return list<array<array-key, mixed>> the decoded query of every request sent so far
     */
    private function queries(FakeHttpClient $http): array
    {
        return array_map(static function (array $sent): array {
            parse_str($sent['request']->getUri()->getQuery(), $query);

            return $query;
        }, $http->sent);
    }

    public function test_a_short_page_does_not_end_a_listing_with_a_larger_total(): void
    {
        // A server that caps pages below the limit asked for must not cut the listing.
        $http = new FakeHttpClient(
            $this->page([$this->item('disk:/f/a', 'file')], total: 3),
            $this->page([$this->item('disk:/f/b', 'file'), $this->item('disk:/f/c', 'file')], total: 3),
        );

        self::assertCount(3, [...$this->resources($http)->list('/f', pageSize: 10)]);
        self::assertCount(2, $http->sent);
    }

    public function test_an_empty_page_ends_a_listing_whose_total_was_not_reached(): void
    {
        $http = new FakeHttpClient($this->page([$this->item('disk:/f/a', 'file')], total: 5), $this->page([], total: 5));

        self::assertCount(1, [...$this->resources($http)->list('/f', pageSize: 1)]);
    }

    public function test_keys_keep_growing_across_pages(): void
    {
        $http = new FakeHttpClient(
            $this->page([$this->item('disk:/f/a', 'file')], total: 2),
            $this->page([$this->item('disk:/f/b', 'file')], total: 2),
        );

        self::assertCount(2, iterator_to_array($this->resources($http)->list('/f', pageSize: 1)));
    }

    public function test_stops_when_the_total_is_reached(): void
    {
        $http = new FakeHttpClient($this->page([$this->item('disk:/f/a', 'file'), $this->item('disk:/f/b', 'file')], total: 2));

        self::assertCount(2, [...$this->resources($http)->list('/f', pageSize: 2)]);
        self::assertCount(1, $http->sent);
    }

    public function test_stops_on_an_empty_page_without_a_total(): void
    {
        $http = new FakeHttpClient(
            $this->page([$this->item('disk:/f/a', 'file'), $this->item('disk:/f/b', 'file')]),
            $this->page([]),
        );

        self::assertCount(2, [...$this->resources($http)->list('/f', pageSize: 2)]);
        self::assertCount(2, $http->sent);
    }

    public function test_a_file_or_an_empty_folder_lists_nothing(): void
    {
        $http = new FakeHttpClient($this->json(200, ['type' => 'file']), $this->json(200, ['type' => 'dir']));

        self::assertSame([], [...$this->resources($http)->list('/a.txt')]);
        self::assertSame([], [...$this->resources($http)->list('/empty')]);
    }

    public function test_a_broken_page_is_unexpected(): void
    {
        $this->expectException(UnexpectedResponse::class);

        [...$this->resources(new FakeHttpClient($this->json(200, ['_embedded' => ['items' => 'x']])))->list('/f')];
    }

    public function test_a_broken_item_is_unexpected(): void
    {
        $this->expectException(UnexpectedResponse::class);

        [...$this->resources(new FakeHttpClient($this->json(200, ['_embedded' => ['items' => ['x']]])))->list('/f')];
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function bad_page_sizes(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'too large' => [10_001];
    }

    #[DataProvider('bad_page_sizes')]
    public function test_refuses_a_bad_page_size(int $size): void
    {
        $this->expectException(InvalidValue::class);

        $this->resources(new FakeHttpClient())->list('/f', pageSize: $size);
    }

    public function test_tells_whether_a_resource_exists(): void
    {
        $http = new FakeHttpClient(
            $this->json(200, ['path' => 'disk:/a']),
            $this->json(404, ['error' => 'DiskNotFoundError']),
        );

        self::assertTrue($this->resources($http)->exists('/a'));
        self::assertFalse($this->resources($http)->exists('/b'));
        parse_str($http->sent[0]['request']->getUri()->getQuery(), $query);
        self::assertSame('path', $query['fields'] ?? null);
    }

    public function test_other_failures_of_exists_are_not_hidden(): void
    {
        $this->expectException(ApiError::class);

        $this->resources(new FakeHttpClient($this->json(403, ['error' => 'ForbiddenError'])))->exists('/a');
    }

    public function test_creates_a_folder(): void
    {
        // Polygon 02-mkdir-base.json: 201 with a Link to the new folder.
        $http = new FakeHttpClient($this->json(201, ['method' => 'GET', 'href' => 'https://cloud-api.yandex.net/v1/disk/resources?path=disk%3A%2Fnew', 'templated' => false]));

        $this->resources($http)->createFolder('/new');

        self::assertSame('PUT', $http->lastRequest()->getMethod());
        self::assertSame('path=disk%3A%2Fnew', $http->lastRequest()->getUri()->getQuery());
    }

    public function test_an_existing_folder_is_a_conflict(): void
    {
        $this->expectException(Conflict::class);

        $this->resources(new FakeHttpClient($this->json(409, $this->error('409-path-points-to-existent-directory.json'))))->createFolder('/a');
    }

    public function test_creates_missing_parents_when_asked(): void
    {
        $http = new FakeHttpClient(
            $this->json(409, $this->error('409-path-doesnt-exist.json')),
            $this->json(409, $this->error('409-path-doesnt-exist.json')),
            $this->json(201, []),
            $this->json(201, []),
            $this->json(201, []),
        );

        $this->resources($http)->createFolder('/a/b/c', recursive: true);

        $paths = array_map(static fn(array $sent): string => urldecode($sent['request']->getUri()->getQuery()), $http->sent);
        self::assertSame(['path=disk:/a/b/c', 'path=disk:/a/b', 'path=disk:/a', 'path=disk:/a/b', 'path=disk:/a/b/c'], $paths);
    }

    public function test_an_existing_folder_is_fine_when_creating_recursively(): void
    {
        $http = new FakeHttpClient(
            $this->json(409, $this->error('409-path-doesnt-exist.json')),
            $this->json(409, $this->error('409-path-points-to-existent-directory.json')),
            $this->json(409, $this->error('409-path-points-to-existent-directory.json')),
        );

        $this->resources($http)->createFolder('/a/b', recursive: true);

        self::assertCount(3, $http->sent);
    }

    public function test_a_file_in_the_way_stops_recursive_creation(): void
    {
        $this->expectException(Conflict::class);

        $this->resources(new FakeHttpClient($this->json(409, $this->error('409-resource-already-exists.json'))))->createFolder('/a', recursive: true);
    }

    public function test_creating_the_root_recursively_does_nothing(): void
    {
        $http = new FakeHttpClient();

        $this->resources($http)->createFolder('/', recursive: true);

        self::assertSame([], $http->sent);
    }

    public function test_copies_a_file_synchronously(): void
    {
        // Polygon 15-copy-file.json: one file is copied at once, 201.
        $http = new FakeHttpClient($this->json(201, ['method' => 'GET', 'href' => 'https://cloud-api.yandex.net/v1/disk/resources?path=disk%3A%2Fb', 'templated' => false]));

        $this->resources($http)->copy('/a', '/b');

        self::assertSame('POST', $http->lastRequest()->getMethod());
        self::assertSame('/v1/disk/resources/copy', $http->lastRequest()->getUri()->getPath());
        self::assertSame('from=disk%3A%2Fa&path=disk%3A%2Fb&overwrite=false', $http->lastRequest()->getUri()->getQuery());
        self::assertSame([], $this->time->pauses);
    }

    public function test_waits_for_a_folder_copy(): void
    {
        // Polygon 18-copy-folder.json and 19-operation-copy-folder.json.
        $http = new FakeHttpClient($this->accepted(), $this->json(200, ['status' => 'in-progress']), $this->json(200, ['status' => 'success']));

        $this->resources($http)->copy('/dir', '/dir-copy', overwrite: true);

        self::assertCount(3, $http->sent);
        self::assertStringContainsString('overwrite=true', $http->sent[0]['request']->getUri()->getQuery());
        self::assertSame(self::OPERATION, (string) $http->lastRequest()->getUri());
    }

    public function test_moves(): void
    {
        $http = new FakeHttpClient($this->accepted(), $this->json(200, ['status' => 'success']));

        $this->resources($http)->move('/dir', '/dir-moved');

        self::assertSame('/v1/disk/resources/move', $http->sent[0]['request']->getUri()->getPath());
        self::assertSame('from=disk%3A%2Fdir&path=disk%3A%2Fdir-moved&overwrite=false', $http->sent[0]['request']->getUri()->getQuery());
    }

    public function test_an_accepted_answer_without_a_link_is_unexpected(): void
    {
        $this->expectException(UnexpectedResponse::class);
        $this->expectExceptionMessage('"href"');

        $this->resources(new FakeHttpClient($this->json(202, ['method' => 'GET'])))->move('/a', '/b');
    }

    public function test_deletes_a_file_to_the_trash(): void
    {
        $http = new FakeHttpClient(new Response(204));

        $this->resources($http)->delete('/a.txt');

        self::assertSame('DELETE', $http->lastRequest()->getMethod());
        self::assertSame('path=disk%3A%2Fa.txt&permanently=false', $http->lastRequest()->getUri()->getQuery());
    }

    public function test_deletes_a_folder_for_good_and_waits(): void
    {
        // Polygon 23-delete-folder-to-trash.json: a folder is deleted asynchronously, 202.
        $http = new FakeHttpClient($this->accepted(), $this->json(200, ['status' => 'success']));

        $this->resources($http)->delete('/dir', permanently: true);

        self::assertSame('path=disk%3A%2Fdir&permanently=true', $http->sent[0]['request']->getUri()->getQuery());
        self::assertCount(2, $http->sent);
    }

    public function test_deletes_only_the_file_with_the_given_md5(): void
    {
        $http = new FakeHttpClient(new Response(204));

        $this->resources($http)->delete('/a.txt', md5: '808E601077B9F7A5663A516C637F6696');

        self::assertStringContainsString('md5=808e601077b9f7a5663a516c637f6696', $http->lastRequest()->getUri()->getQuery());
    }

    public function test_refuses_a_malformed_md5(): void
    {
        $this->expectException(InvalidValue::class);

        $this->resources(new FakeHttpClient())->delete('/a.txt', md5: 'abc');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function roots(): iterable
    {
        yield 'disk root' => ['/'];
        yield 'app folder' => ['app:/'];
    }

    #[DataProvider('roots')]
    public function test_refuses_to_delete_a_root(string $root): void
    {
        $http = new FakeHttpClient();

        try {
            $this->resources($http)->delete($root, permanently: true);
            self::fail('Expected InvalidValue');
        } catch (InvalidValue) {
            self::assertSame([], $http->sent);
        }
    }

    public function test_a_missing_resource_is_not_found(): void
    {
        // Polygon 22-delete-file-404.json.
        $this->expectException(NotFound::class);

        $this->resources(new FakeHttpClient($this->json(404, ['error' => 'DiskNotFoundError'])))->delete('/missing.txt');
    }

    public function test_refuses_an_invalid_path_before_any_request(): void
    {
        $this->expectException(InvalidValue::class);

        $this->resources(new FakeHttpClient())->get('/a/../b');
    }

    public function test_sets_custom_properties_with_patch(): void
    {
        // spec/10-files.md, "Добавление метаинформации": PATCH with {"custom_properties": {...}}, answer Resource.
        $http = new FakeHttpClient($this->json(200, $this->item('disk:/a.txt', 'file') + ['custom_properties' => ['foo' => '1', 'bar' => '2']]));

        $file = $this->resources($http)->setCustomProperties('/a.txt', ['foo' => '1', 'bar' => '2', 'gone' => null]);

        $request = $http->lastRequest();
        self::assertSame('PATCH', $request->getMethod());
        self::assertSame('/v1/disk/resources', $request->getUri()->getPath());
        self::assertSame('{"custom_properties":{"foo":"1","bar":"2","gone":null}}', (string) $request->getBody());
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame('disk:/a.txt', $query['path'] ?? null);
        self::assertSame(['foo' => '1', 'bar' => '2'], $file->customProperties);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function invalid_properties(): iterable
    {
        yield 'nothing' => [[]];
        yield 'empty key' => [['' => 'a']];
        yield 'nested array' => [['a' => ['b' => 'c']]];
        yield 'object' => [['a' => new \stdClass()]];
        yield 'over 1024 characters' => [['a' => str_repeat('x', 1020)]];
    }

    /**
     * @param array<array-key, mixed> $properties
     */
    #[DataProvider('invalid_properties')]
    public function test_refuses_invalid_custom_properties_before_any_request(array $properties): void
    {
        $http = new FakeHttpClient();

        try {
            // @phpstan-ignore argument.type (invalid on purpose)
            $this->resources($http)->setCustomProperties('/a.txt', $properties);
            self::fail('Expected InvalidValue');
        } catch (InvalidValue) {
        }

        self::assertSame([], $http->sent);
    }

    public function test_keeps_property_names_made_of_digits(): void
    {
        $http = new FakeHttpClient($this->json(200, $this->item('disk:/a.txt', 'file') + ['custom_properties' => ['2024' => 'x']]));

        $file = $this->resources($http)->setCustomProperties('/a.txt', ['2024' => 'x']);

        self::assertSame('{"custom_properties":{"2024":"x"}}', (string) $http->lastRequest()->getBody());
        self::assertSame([2024 => 'x'], $file->customProperties);
    }

    public function test_counts_the_limit_of_custom_properties_in_characters(): void
    {
        // 1024 is the length of the object; multibyte letters count once.
        $http = new FakeHttpClient($this->json(200, $this->item('disk:/a.txt', 'file')));
        $value = str_repeat('я', 1024 - \strlen('{"a":""}'));

        $this->resources($http)->setCustomProperties('/a.txt', ['a' => $value]);

        self::assertCount(1, $http->sent);
    }

    public function test_lists_all_files_page_by_page(): void
    {
        // spec/10-files.md, "Плоский список": FilesResourceList without total; a short page is the last one.
        $http = new FakeHttpClient(
            $this->json(200, ['items' => [$this->item('disk:/a.png', 'file'), $this->item('disk:/b/c.png', 'file')], 'limit' => 2, 'offset' => 0]),
            $this->json(200, ['items' => [$this->item('disk:/d.mp4', 'file')], 'limit' => 2, 'offset' => 2]),
        );

        $files = [...$this->resources($http)->files([MediaType::Image, MediaType::Video], 2)];

        self::assertSame(['a.png', 'c.png', 'd.mp4'], array_map(static fn(DiskResource $file): string => $file->name, $files));
        self::assertCount(2, $http->sent);
        self::assertSame('/v1/disk/resources/files', $http->lastRequest()->getUri()->getPath());
        parse_str($http->lastRequest()->getUri()->getQuery(), $query);
        self::assertSame('image,video', $query['media_type'] ?? null);
        self::assertSame('2', $query['offset'] ?? null);
        self::assertSame('2', $query['limit'] ?? null);
        self::assertIsString($query['fields'] ?? null);
        self::assertStringContainsString('items.md5', $query['fields']);
    }

    public function test_lists_all_files_without_a_filter(): void
    {
        $http = new FakeHttpClient($this->json(200, ['items' => [], 'limit' => 100, 'offset' => 0]));

        self::assertSame([], [...$this->resources($http)->files()]);
        parse_str($http->lastRequest()->getUri()->getQuery(), $query);
        self::assertArrayNotHasKey('media_type', $query);
    }

    public function test_reads_the_last_uploaded_files(): void
    {
        // spec/10-files.md, "Последние загруженные": LastUploadedResourceList, no offset.
        $http = new FakeHttpClient($this->json(200, ['items' => [$this->item('disk:/new.txt', 'file'), $this->item('disk:/old.txt', 'file')], 'limit' => 5]));

        $files = $this->resources($http)->lastUploaded(5, [MediaType::Document]);

        self::assertSame(['new.txt', 'old.txt'], array_map(static fn(DiskResource $file): string => $file->name, $files));
        self::assertSame('/v1/disk/resources/last-uploaded', $http->lastRequest()->getUri()->getPath());
        parse_str($http->lastRequest()->getUri()->getQuery(), $query);
        self::assertSame('5', $query['limit'] ?? null);
        self::assertSame('document', $query['media_type'] ?? null);
        self::assertArrayNotHasKey('offset', $query);
    }

    public function test_last_uploaded_items_must_be_a_list(): void
    {
        $this->expectException(UnexpectedResponse::class);

        $this->resources(new FakeHttpClient($this->json(200, ['items' => 'none'])))->lastUploaded();
    }

    /**
     * @return iterable<string, array{\Closure(HttpResources): mixed}>
     */
    public static function invalid_listings(): iterable
    {
        yield 'unknown media type in files' => [static fn(HttpResources $r): iterable => $r->files([MediaType::Unknown])];
        yield 'page size 0' => [static fn(HttpResources $r): iterable => $r->files([], 0)];
        yield 'unknown media type in last uploaded' => [static fn(HttpResources $r): array => $r->lastUploaded(20, [MediaType::Unknown])];
        yield 'limit 0' => [static fn(HttpResources $r): array => $r->lastUploaded(0)];
        yield 'limit over 10000' => [static fn(HttpResources $r): array => $r->lastUploaded(10_001)];
        // @phpstan-ignore argument.type (invalid on purpose)
        yield 'not a media type' => [static fn(HttpResources $r): array => $r->lastUploaded(20, ['image'])];
    }

    /**
     * @param \Closure(HttpResources): mixed $call
     */
    #[DataProvider('invalid_listings')]
    public function test_refuses_invalid_listing_options_at_once(\Closure $call): void
    {
        $http = new FakeHttpClient();

        try {
            $call($this->resources($http));
            self::fail('Expected InvalidValue');
        } catch (InvalidValue) {
        }

        self::assertSame([], $http->sent);
    }

    private function resources(FakeHttpClient $http): HttpResources
    {
        $api = new ApiClient($http, new Psr17Factory(), AccessToken::fromString('y0_test_token'), new ErrorMapper($this->time));

        return new HttpResources($api, new HttpOperations($api, $this->time, $this->time));
    }

    /**
     * @return array<string, mixed>
     */
    private function item(string $path, string $type): array
    {
        return [
            'path' => $path,
            'type' => $type,
            'name' => basename($path),
            'created' => '2026-12-08T22:48:12+00:00',
            'modified' => '2026-12-08T22:48:12+00:00',
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function page(array $items, ?int $total = null): Response
    {
        $embedded = ['items' => $items];
        if ($total !== null) {
            $embedded['total'] = $total;
        }

        return $this->json(200, ['type' => 'dir', '_embedded' => $embedded]);
    }

    private function accepted(): Response
    {
        return $this->json(202, ['method' => 'GET', 'href' => self::OPERATION, 'templated' => false]);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function json(int $status, array $data): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function fixture(string $name): array
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/../../../Fixtures/resources/' . $name), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($data));

        return $data;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function error(string $name): array
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/../../../Fixtures/errors/' . $name), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($data));

        return $data;
    }
}
