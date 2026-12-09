<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Integration\Publication\Infrastructure;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Publication\Domain\PublicAccess;
use Voyanara\YandexDisk\Publication\Domain\PublicRight;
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

    public function test_reads_access_settings(): void
    {
        // spec/20-publish-public-trash.md, "Получение списка всех настроек доступа": the example of the docs.
        $http = new FakeHttpClient($this->json(200, [
            'accesses' => [
                ['id' => 1130000066112015, 'type' => 'user', 'rights' => ['read'], 'org_id' => 8012499],
                ['id' => 32, 'type' => 'group', 'rights' => ['write'], 'org_id' => 8012499],
                ['rights' => ['read_with_password_without_download'], 'org_id' => 8012499, 'type' => 'macro', 'macros' => ['employees']],
                ['id' => '99999999999999999999', 'type' => 'outer_user', 'rights' => ['comment']],
            ],
            'available_until' => null,
            'password' => 'absde',
        ]));

        $settings = $this->publications($http)->settings('/bar/photo.png');

        self::assertNull($settings->availableUntil);
        self::assertTrue($settings->hasPassword);
        self::assertCount(4, $settings->accesses);
        [$user, $group, $macro, $outer] = $settings->accesses;
        self::assertSame(['user', '1130000066112015', PublicRight::Read, 8012499], [$user->type, $user->id, $user->right, $user->orgId]);
        self::assertSame(['group', '32', PublicRight::Write], [$group->type, $group->id, $group->right]);
        self::assertSame(['macro', 'employees', PublicRight::ReadWithPasswordWithoutDownload], [$macro->type, $macro->macro, $macro->right]);
        self::assertSame(['outer_user', '99999999999999999999', PublicRight::Unknown], [$outer->type, $outer->id, $outer->right]);
        self::assertSame('/v1/disk/public/resources/public-settings', $http->lastRequest()->getUri()->getPath());
        parse_str($http->lastRequest()->getUri()->getQuery(), $query);
        self::assertSame(['path' => 'disk:/bar/photo.png', 'allow_address_access' => 'true'], $query);
    }

    /**
     * @return iterable<string, array{\Closure(HttpPublications): mixed, string}>
     */
    public static function settings_calls(): iterable
    {
        yield 'settings' => [static fn(HttpPublications $p): mixed => $p->settings('app:/docs/a.pdf'), '/v1/disk/public/resources/public-settings'];
        yield 'change' => [static function (HttpPublications $p): void {
            $p->changeSettings('app:/docs/a.pdf', availableUntil: 60);
        }, '/v1/disk/public/resources/public-settings'];
        yield 'available' => [static fn(HttpPublications $p): mixed => $p->availableSettings('app:/docs/a.pdf'), '/v1/disk/public/resources/public-settings/available-settings'];
    }

    /**
     * @param \Closure(HttpPublications): mixed $call
     */
    #[DataProvider('settings_calls')]
    public function test_settings_resolve_a_path_of_the_application_folder(\Closure $call, string $endpoint): void
    {
        // Live API, 09.12.2026: public-settings answers 404 for "app:/…"; it needs the real "disk:/Приложения/…".
        $http = new FakeHttpClient(
            $this->json(200, ['path' => 'disk:/Приложения/My App/docs/a.pdf']),
            $this->json(200, ['permissions' => []]),
        );

        $call($this->publications($http));

        [$meta, $settings] = array_map(static fn(array $sent): \Psr\Http\Message\RequestInterface => $sent['request'], $http->sent);
        parse_str($meta->getUri()->getQuery(), $metaQuery);
        parse_str($settings->getUri()->getQuery(), $query);
        self::assertSame(['/v1/disk/resources', 'app:/docs/a.pdf', 'path'], [$meta->getUri()->getPath(), $metaQuery['path'] ?? null, $metaQuery['fields'] ?? null]);
        self::assertSame([$endpoint, 'disk:/Приложения/My App/docs/a.pdf'], [$settings->getUri()->getPath(), $query['path'] ?? null]);
    }

    public function test_a_disk_path_needs_no_extra_request(): void
    {
        $http = new FakeHttpClient($this->json(200, ['permissions' => []]));

        $this->publications($http)->availableSettings('disk:/docs/a.pdf');

        self::assertCount(1, $http->sent);
    }

    public function test_an_answer_without_a_path_is_unexpected(): void
    {
        $this->expectException(UnexpectedResponse::class);

        $this->publications(new FakeHttpClient($this->json(200, ['name' => 'a.pdf'])))->settings('app:/a.pdf');
    }

    public function test_the_password_stays_out_of_the_settings(): void
    {
        $settings = $this->publications(new FakeHttpClient($this->json(200, ['available_until' => 604800, 'password' => 'absde'])))->settings('/a');

        self::assertSame(604800, $settings->availableUntil);
        self::assertSame([], $settings->accesses);
        self::assertStringNotContainsString('absde', print_r($settings, true));
    }

    public function test_settings_without_a_password(): void
    {
        $settings = $this->publications(new FakeHttpClient($this->json(200, ['available_until' => null])))->settings('/a');

        self::assertFalse($settings->hasPassword);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function broken_settings(): iterable
    {
        yield 'accesses not a list' => [['accesses' => 'all']];
        yield 'access not an object' => [['accesses' => ['all']]];
    }

    /**
     * @param array<array-key, mixed> $answer
     */
    #[DataProvider('broken_settings')]
    public function test_broken_settings_are_unexpected(array $answer): void
    {
        $this->expectException(UnexpectedResponse::class);

        $this->publications(new FakeHttpClient($this->json(200, $answer)))->settings('/a');
    }

    public function test_changes_access_settings(): void
    {
        // spec/20-publish-public-trash.md, "Изменение настроек": PATCH without the public_settings wrapper; accesses
        // count only with allow_address_access=true.
        $http = new FakeHttpClient(new Response(200, [], ''));

        $this->publications($http)->changeSettings('/bar', 604800, 'A12345', [
            PublicAccess::employees(999, PublicRight::ReadWithPassword),
            PublicAccess::user('1130000065996970', PublicRight::Read),
            PublicAccess::group(100, PublicRight::Write),
            PublicAccess::department(0, PublicRight::Read),
            PublicAccess::everyone(PublicRight::ReadWithoutDownload),
        ]);

        $request = $http->lastRequest();
        self::assertSame('PATCH', $request->getMethod());
        self::assertSame('/v1/disk/public/resources/public-settings', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame(['path' => 'disk:/bar', 'allow_address_access' => 'true'], $query);
        self::assertSame(
            '{"available_until":604800,"password":"A12345","accesses":['
            . '{"type":"macro","macros":["employees"],"org_id":999,"rights":["read_with_password"]},'
            . '{"type":"user","id":1130000065996970,"rights":["read"]},'
            . '{"type":"group","id":100,"rights":["write"]},'
            . '{"type":"department","id":0,"rights":["read"]},'
            . '{"type":"macro","macros":["all"],"rights":["read_without_download"]}]}',
            (string) $request->getBody(),
        );
    }

    public function test_odd_access_entries_do_not_break_the_settings(): void
    {
        // The PATCH example of the docs sends "rights": []; such an entry may come back.
        $settings = $this->publications(new FakeHttpClient($this->json(200, ['accesses' => [
            ['type' => 'user', 'id' => 5, 'rights' => []],
            ['rights' => ['read']],
        ]])))->settings('/a');

        self::assertSame([PublicRight::Unknown, PublicRight::Read], [$settings->accesses[0]->right, $settings->accesses[1]->right]);
        self::assertSame('unknown', $settings->accesses[1]->type);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function odd_change_answers(): iterable
    {
        yield 'empty' => [''];
        yield 'text' => ['OK'];
        yield 'a JSON list' => ['[{"a":1}]'];
        yield 'a JSON string' => ['"done"'];
    }

    #[DataProvider('odd_change_answers')]
    public function test_any_success_body_of_a_change_is_fine(string $body): void
    {
        // The answer of PATCH public-settings is not documented: once it is 2xx, the change is applied.
        $http = new FakeHttpClient(new Response(200, [], $body));

        $this->publications($http)->changeSettings('/bar', availableUntil: 60);

        self::assertCount(1, $http->sent);
    }

    public function test_changes_only_the_lifetime_without_address_access(): void
    {
        $http = new FakeHttpClient(new Response(200, [], '{}'));

        $this->publications($http)->changeSettings('/bar', availableUntil: 0);

        parse_str($http->lastRequest()->getUri()->getQuery(), $query);
        self::assertSame(['path' => 'disk:/bar'], $query);
        self::assertSame('{"available_until":0}', (string) $http->lastRequest()->getBody());
    }

    public function test_the_password_stays_out_of_traces(): void
    {
        try {
            $this->publications(new FakeHttpClient($this->json(404, ['error' => 'DiskNotFoundError'])))->changeSettings('/bar', password: 'Secret-Pass-42', accesses: [PublicAccess::everyone(PublicRight::ReadWithPassword)]);
            self::fail('Expected NotFound');
        } catch (NotFound $e) {
            self::assertTraceHasNoSecret($e, 'Secret-Pass-42');
        }
    }

    /**
     * @return iterable<string, array{\Closure(HttpPublications): void}>
     */
    public static function invalid_changes(): iterable
    {
        yield 'nothing' => [static fn(HttpPublications $p) => $p->changeSettings('/a')];
        yield 'negative lifetime' => [static fn(HttpPublications $p) => $p->changeSettings('/a', -1)];
        yield 'empty password' => [static fn(HttpPublications $p) => $p->changeSettings('/a', password: '')];
        // @phpstan-ignore argument.type (invalid on purpose)
        yield 'not an access' => [static fn(HttpPublications $p) => $p->changeSettings('/a', accesses: [['type' => 'macro']])];
        yield 'password right without a password' => [static fn(HttpPublications $p) => $p->changeSettings('/a', accesses: [PublicAccess::everyone(PublicRight::ReadWithPassword)])];
        yield 'password not in UTF-8' => [static fn(HttpPublications $p) => $p->changeSettings('/a', password: "\xC3\x28")];
        yield 'unknown right read back' => [static fn(HttpPublications $p) => $p->changeSettings('/a', accesses: [PublicAccess::fromApi('user', PublicRight::Unknown, '5', null, null)])];
        yield 'unknown type read back' => [static fn(HttpPublications $p) => $p->changeSettings('/a', accesses: [PublicAccess::fromApi('outer_user', PublicRight::Read, '5', null, null)])];
    }

    /**
     * @param \Closure(HttpPublications): void $change
     */
    #[DataProvider('invalid_changes')]
    public function test_refuses_an_invalid_change_before_any_request(\Closure $change): void
    {
        $http = new FakeHttpClient();

        try {
            $change($this->publications($http));
            self::fail('Expected InvalidValue');
        } catch (InvalidValue) {
        }

        self::assertSame([], $http->sent);
    }

    public function test_reads_available_settings(): void
    {
        // spec/20-publish-public-trash.md, "Получение списка своих настроек": the example of the docs.
        $http = new FakeHttpClient($this->json(200, [
            'permissions' => ['read', 'read_with_password', 'read_with_password_without_download', 'read_without_download', 'write', 'comment'],
            'address_access_sharing' => 'all',
            'use_sharing' => true,
            'macro_sharing' => 'all',
            'default' => [],
        ]));

        $available = $this->publications($http)->availableSettings('/bar/photo.png');

        self::assertSame([PublicRight::Read, PublicRight::ReadWithPassword, PublicRight::ReadWithPasswordWithoutDownload, PublicRight::ReadWithoutDownload, PublicRight::Write, PublicRight::Unknown], $available->permissions);
        self::assertTrue($available->allows(PublicRight::Write));
        self::assertSame('all', $available->addressAccessSharing);
        self::assertTrue($available->useSharing);
        self::assertSame('all', $available->macroSharing);
        self::assertSame(['default' => []], $available->extra);
        self::assertSame('/v1/disk/public/resources/public-settings/available-settings', $http->lastRequest()->getUri()->getPath());
    }

    public function test_available_settings_may_be_sparse(): void
    {
        $available = $this->publications(new FakeHttpClient($this->json(200, [])))->availableSettings('/a');

        self::assertSame([], $available->permissions);
        self::assertFalse($available->allows(PublicRight::Read));
        self::assertNull($available->useSharing);
    }

    public function test_permissions_that_are_not_a_list_are_unexpected(): void
    {
        $this->expectException(UnexpectedResponse::class);

        $this->publications(new FakeHttpClient($this->json(200, ['permissions' => 'read'])))->availableSettings('/a');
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
