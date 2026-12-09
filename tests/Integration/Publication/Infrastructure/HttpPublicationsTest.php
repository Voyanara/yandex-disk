<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Publication\Infrastructure;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Publication\Domain\PublishedResource;
use Voyanara\YandexDisk\Publication\Infrastructure\HttpPublications;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\AccessToken;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ErrorMapper;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;
use Voyanara\YandexDisk\Tests\Support\FakeHttpClient;
use Voyanara\YandexDisk\Tests\Support\FrozenClock;

/**
 * Publishing: docs-official/spec/20-publish-public-trash.md. Polygon 28-publish.json: 200 with a Link only; the key
 * and the link come from the metadata (29-public-meta-no-token.json shows their form).
 */
final class HttpPublicationsTest extends TestCase
{
    use AssertsNoSecretLeak;

    private const string KEY = 'cZSspRkccAmAs5a0TQD0E+5piJSbT+Np2DcQY82TFh46KmOmOrYWZXL7Q7+OZRTAq/J6bpmRyOJonT3VoXnDag==';

    public function test_publishes_and_reads_the_link(): void
    {
        $http = new FakeHttpClient(
            $this->json(200, ['method' => 'GET', 'href' => 'https://cloud-api.yandex.net/v1/disk/resources?path=disk%3A%2Fa.txt', 'templated' => false]),
            $this->json(200, ['path' => 'disk:/a.txt', 'type' => 'file', 'name' => 'a.txt', 'public_key' => self::KEY, 'public_url' => 'https://yadi.sk/i/rPMUvmy9pQe6DQ', 'size' => 18, 'modified' => '2026-12-08T22:48:12+00:00']),
        );

        $published = $this->publications($http)->publish('/a.txt');

        self::assertSame(self::KEY, $published->publicKey->value());
        self::assertSame('https://yadi.sk/i/rPMUvmy9pQe6DQ', $published->publicUrl?->value());
        self::assertSame('disk:/a.txt', $published->path->value);
        self::assertSame(ResourceType::File, $published->type);
        self::assertSame(18, $published->size);
        self::assertSame('PUT', $http->sent[0]['request']->getMethod());
        self::assertSame('/v1/disk/resources/publish', $http->sent[0]['request']->getUri()->getPath());
        self::assertSame('path=disk%3A%2Fa.txt', $http->sent[0]['request']->getUri()->getQuery());
        self::assertStringContainsString('public_key', urldecode($http->lastRequest()->getUri()->getQuery()));
    }

    public function test_an_answer_without_a_key_is_unexpected(): void
    {
        $http = new FakeHttpClient(
            $this->json(200, ['href' => 'https://cloud-api.yandex.net/v1/disk/resources?path=disk%3A%2Fa.txt']),
            $this->json(200, ['path' => 'disk:/a.txt', 'type' => 'file', 'name' => 'a.txt']),
        );

        $this->expectException(UnexpectedResponse::class);
        $this->expectExceptionMessage('"public_key"');

        $this->publications($http)->publish('/a.txt');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function broken_answers(): iterable
    {
        $item = ['path' => 'disk:/a.txt', 'type' => 'file', 'name' => 'a.txt', 'public_key' => self::KEY];

        yield 'key with spaces' => [['public_key' => 'a b'] + $item];
        yield 'link with a script scheme' => [['public_url' => 'javascript:alert(1)'] + $item];
        yield 'trash path' => [['path' => 'trash:/a'] + $item];
        yield 'unknown type' => [['type' => 'link'] + $item];
    }

    /**
     * @param array<string, mixed> $answer
     */
    #[DataProvider('broken_answers')]
    public function test_a_broken_answer_is_unexpected(array $answer): void
    {
        $http = new FakeHttpClient($this->json(200, ['href' => 'x']), $this->json(200, $answer));

        try {
            $this->publications($http)->publish('/a.txt');
            self::fail('Expected UnexpectedResponse');
        } catch (UnexpectedResponse $e) {
            self::assertStringNotContainsString('alert', $e->getMessage());
        }
    }

    public function test_the_key_of_a_broken_answer_stays_out_of_traces(): void
    {
        $http = FakeHttpClient::forgetful(
            $this->json(200, ['href' => 'x']),
            $this->json(200, ['path' => 'disk:/a', 'type' => 'link', 'name' => 'a', 'public_key' => 'KEYSECRET42', 'public_url' => 'https://yadi.sk/d/URLSECRET42']),
        );

        try {
            $this->publications($http)->publish('/a');
            self::fail('Expected UnexpectedResponse');
        } catch (UnexpectedResponse $e) {
            self::assertTraceHasNoSecret($e, 'KEYSECRET42');
            self::assertTraceHasNoSecret($e, 'URLSECRET42');
        }
    }

    public function test_a_capped_page_does_not_end_the_list(): void
    {
        // Asked for 100, the server applied 2: a page of 2 is not the last one.
        $item = static fn(string $name): array => ['path' => 'disk:/' . $name, 'type' => 'file', 'name' => $name, 'public_key' => self::KEY];
        $http = new FakeHttpClient(
            $this->json(200, ['items' => [$item('a'), $item('b')], 'limit' => 2, 'offset' => 0]),
            $this->json(200, ['items' => [$item('c')], 'limit' => 2, 'offset' => 2]),
        );

        self::assertCount(3, [...$this->publications($http)->list()]);
    }

    public function test_an_offset_other_than_asked_is_unexpected(): void
    {
        $item = ['path' => 'disk:/a', 'type' => 'file', 'name' => 'a', 'public_key' => self::KEY];
        $http = new FakeHttpClient(
            $this->json(200, ['items' => [$item], 'limit' => 1, 'offset' => 0]),
            $this->json(200, ['items' => [$item], 'limit' => 1, 'offset' => 0]),
        );

        $this->expectException(UnexpectedResponse::class);
        $this->expectExceptionMessage('"offset"');

        [...$this->publications($http)->list(pageSize: 1)];
    }

    public function test_a_missing_resource_is_not_found(): void
    {
        $this->expectException(NotFound::class);

        $this->publications(new FakeHttpClient($this->json(404, ['error' => 'DiskNotFoundError'])))->publish('/missing');
    }

    public function test_unpublishes(): void
    {
        $http = new FakeHttpClient($this->json(200, ['href' => 'https://cloud-api.yandex.net/v1/disk/resources?path=disk%3A%2Fa.txt']));

        $this->publications($http)->unpublish('/a.txt');

        self::assertSame('PUT', $http->lastRequest()->getMethod());
        self::assertSame('/v1/disk/resources/unpublish', $http->lastRequest()->getUri()->getPath());
    }

    public function test_lists_published_resources_page_by_page(): void
    {
        // The list has no "total": it ends with a short page.
        $item = static fn(string $name): array => ['path' => 'disk:/' . $name, 'type' => 'file', 'name' => $name, 'public_key' => self::KEY];
        $http = new FakeHttpClient(
            $this->json(200, ['items' => [$item('a'), $item('b')], 'type' => 'file', 'limit' => 2, 'offset' => 0]),
            $this->json(200, ['items' => [$item('c')], 'type' => 'file', 'limit' => 2, 'offset' => 2]),
        );

        $names = array_map(static fn(PublishedResource $resource): string => $resource->name, [...$this->publications($http)->list(ResourceType::File, pageSize: 2)]);

        self::assertSame(['a', 'b', 'c'], $names);
        parse_str($http->lastRequest()->getUri()->getQuery(), $query);
        self::assertSame(['2', '2', 'file'], [$query['limit'] ?? null, $query['offset'] ?? null, $query['type'] ?? null]);
        self::assertSame('/v1/disk/resources/public', $http->lastRequest()->getUri()->getPath());
    }

    public function test_refuses_a_bad_page_size_at_once(): void
    {
        $this->expectException(InvalidValue::class);

        $this->publications(new FakeHttpClient())->list(pageSize: 10_001);
    }

    private function publications(FakeHttpClient $http): HttpPublications
    {
        return new HttpPublications(new ApiClient($http, new Psr17Factory(), AccessToken::fromString('y0_test_token'), new ErrorMapper(new FrozenClock(new \DateTimeImmutable()))));
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function json(int $status, array $data): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
    }
}
