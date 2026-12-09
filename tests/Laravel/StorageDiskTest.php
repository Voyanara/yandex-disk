<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Laravel;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Nyholm\Psr7\Response;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Voyanara\YandexDisk\Laravel\MissingToken;
use Voyanara\YandexDisk\Laravel\YandexDiskFilesystemAdapter;
use Voyanara\YandexDisk\Laravel\YandexDiskServiceProvider;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;
use Voyanara\YandexDisk\YandexDisk;

final class StorageDiskTest extends PackageTestCase
{
    use AssertsNoSecretLeak;

    private const string OTHER_TOKEN = 'y0_AgAAAAAAdiskOWNtokenVALUE0123456789xyz';
    private const string UPLOAD_LINK = 'https://uploader811mbaeji.disk.yandex.net/upload-target/20261208T234812.secret';
    private const string DOWNLOAD_LINK = 'https://downloader.disk.yandex.ru/disk/0a9a5018/secret?uid=1';

    public function test_the_yandex_disk_is_added_to_the_filesystems(): void
    {
        // Laravel joins the prefixes of scoped disks with directory_separator ?? DIRECTORY_SEPARATOR (a backslash on Windows).
        self::assertSame(['driver' => 'yandex-disk', 'directory_separator' => '/'], $this->config()->get('filesystems.disks.yandex'));
    }

    /**
     * @param Application $app
     */
    protected function defineOwnYandexDisk($app): void
    {
        $app->make(Repository::class)->set('filesystems.disks.yandex', ['driver' => 'local', 'root' => sys_get_temp_dir()]);
    }

    #[DefineEnvironment('defineOwnYandexDisk')]
    public function test_a_yandex_disk_of_the_application_is_kept(): void
    {
        self::assertSame(['driver' => 'local', 'root' => sys_get_temp_dir()], $this->config()->get('filesystems.disks.yandex'));
    }

    public function test_the_disk_without_any_token_reports_it_when_used(): void
    {
        $this->expectException(MissingToken::class);

        Storage::disk('yandex');
    }

    public function test_the_disk_works_through_the_client_singleton(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp();

        $disk = $this->yandexDisk(Storage::disk('yandex'));

        self::assertSame($this->application()->make(YandexDisk::class), $disk->client());
    }

    public function test_put_and_get_go_to_yandex_disk(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $http = $this->fakeHttp(
            $this->link(self::UPLOAD_LINK, 'PUT'),
            new Response(201),
            $this->fileMeta(),
            $this->link(self::DOWNLOAD_LINK, 'GET'),
            new Response(200, [], 'Hello, Disk'),
        );

        self::assertTrue(Storage::disk('yandex')->put('reports/2026.txt', 'Hello, Disk'));
        self::assertSame('Hello, Disk', Storage::disk('yandex')->get('reports/2026.txt'));

        $upload = $http->sent[0]['request'];
        self::assertSame('/v1/disk/resources/upload', $upload->getUri()->getPath());
        self::assertStringContainsString('path=' . rawurlencode('app:/reports/2026.txt'), $upload->getUri()->getQuery());
        self::assertSame('OAuth ' . self::TOKEN, $upload->getHeaderLine('Authorization'));
        self::assertSame('Hello, Disk', $http->sent[1]['body']);
        self::assertSame('', $http->sent[1]['request']->getHeaderLine('Authorization'));
    }

    public function test_a_disk_may_have_a_token_of_its_own(): void
    {
        $http = $this->fakeHttp($this->link(self::UPLOAD_LINK, 'PUT'), new Response(201));

        $disk = $this->yandexDisk(Storage::build(['driver' => 'yandex-disk', 'token' => self::OTHER_TOKEN]));
        $disk->put('a.txt', 'a');

        self::assertFalse($this->application()->resolved(YandexDisk::class), 'The package client was built for nothing.');
        self::assertSame('OAuth ' . self::OTHER_TOKEN, $http->sent[0]['request']->getHeaderLine('Authorization'));
    }

    public function test_a_disk_with_its_own_token_ignores_a_broken_package_token(): void
    {
        $this->config()->set('yandex-disk.token', ['not', 'a', 'string']);
        $this->fakeHttp();

        $disk = $this->yandexDisk(Storage::build(['driver' => 'yandex-disk', 'token' => self::OTHER_TOKEN]));

        self::assertNotSame($this->application()->make('yandex-disk.http_client'), $disk->client());
    }

    public function test_a_disk_with_the_package_token_shares_the_singleton(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp();

        $disk = $this->yandexDisk(Storage::build(['driver' => 'yandex-disk', 'token' => self::TOKEN]));

        self::assertSame($this->application()->make(YandexDisk::class), $disk->client());
    }

    public function test_a_disk_token_of_a_wrong_type_is_refused_clearly(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('token of the disk');

        Storage::build(['driver' => 'yandex-disk', 'token' => 12345]);
    }

    public function test_the_root_comes_from_the_package_config(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->config()->set('yandex-disk.root', 'disk:/Backups');
        $http = $this->fakeHttp($this->link(self::UPLOAD_LINK, 'PUT'), new Response(201));

        Storage::disk('yandex')->put('db.sql', 'dump');

        self::assertStringContainsString('path=' . rawurlencode('disk:/Backups/db.sql'), $http->sent[0]['request']->getUri()->getQuery());
        self::assertSame('disk:/Backups/db.sql', Storage::disk('yandex')->path('db.sql'));
    }

    public function test_the_root_of_the_disk_wins(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->config()->set('yandex-disk.root', 'disk:/Backups');
        $http = $this->fakeHttp($this->link(self::UPLOAD_LINK, 'PUT'), new Response(201));

        Storage::build(['driver' => 'yandex-disk', 'root' => 'app:/media'])->put('cat.jpg', 'jpeg');

        self::assertStringContainsString('path=' . rawurlencode('app:/media/cat.jpg'), $http->sent[0]['request']->getUri()->getQuery());
    }

    public function test_deleting_is_for_good_by_default(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $http = $this->fakeHttp(new Response(204));

        Storage::disk('yandex')->deleteDirectory('old');

        self::assertSame('DELETE', $http->lastRequest()->getMethod());
        self::assertStringContainsString('permanently=true', $http->lastRequest()->getUri()->getQuery());
    }

    public function test_the_package_may_send_deleted_files_to_the_trash(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->config()->set('yandex-disk.trash', 'true');
        $http = $this->fakeHttp(new Response(204));

        Storage::disk('yandex')->deleteDirectory('old');

        self::assertSame('DELETE', $http->lastRequest()->getMethod());
        self::assertStringContainsString('permanently=false', $http->lastRequest()->getUri()->getQuery());
    }

    public function test_a_disk_may_send_deleted_files_to_the_trash(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $http = $this->fakeHttp(new Response(204));

        Storage::build(['driver' => 'yandex-disk', 'trash' => true])->deleteDirectory('old');

        self::assertSame('DELETE', $http->lastRequest()->getMethod());
        self::assertStringContainsString('permanently=false', $http->lastRequest()->getUri()->getQuery());
    }

    public function test_a_trash_option_that_is_not_a_flag_is_refused_clearly(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('trash of the disk');

        Storage::build(['driver' => 'yandex-disk', 'trash' => 'sometimes']);
    }

    public function test_url_is_not_supported(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no public URL');

        $this->yandexDisk(Storage::disk('yandex'))->url('a.txt');
    }

    public function test_temporary_urls_need_a_builder_of_the_application(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp();
        $disk = $this->yandexDisk(Storage::disk('yandex'));

        self::assertFalse($disk->providesTemporaryUrls());
        $this->expectException(RuntimeException::class);

        $disk->temporaryUrl('a.txt', new DateTimeImmutable('+5 minutes'));
    }

    public function test_temporary_urls_come_from_the_builder_of_the_application(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp();
        $disk = $this->yandexDisk(Storage::disk('yandex'));

        $disk->buildTemporaryUrlsUsing(
            // Laravel binds the builder to the disk, so it cannot be static.
            fn(string $path, DateTimeInterface $expiration): string => 'https://app.test/files/' . $path . '?expires=' . $expiration->getTimestamp(),
        );

        self::assertTrue($disk->providesTemporaryUrls());
        self::assertSame('https://app.test/files/a.txt?expires=1798761600', $disk->temporaryUrl('a.txt', new DateTimeImmutable('2027-01-01 00:00:00 UTC')));
    }

    public function test_the_disk_does_not_show_its_token(): void
    {
        $this->fakeHttp();

        $disk = Storage::build(['driver' => 'yandex-disk', 'token' => self::OTHER_TOKEN]);

        self::assertNoSecretLeak($disk, self::OTHER_TOKEN);
    }

    public function test_a_failing_disk_does_not_show_its_token_in_the_trace(): void
    {
        $this->config()->set('yandex-disk.operation_timeout', -1);
        $this->fakeHttp();

        try {
            Storage::build(['driver' => 'yandex-disk', 'token' => self::OTHER_TOKEN]);
            self::fail('A negative timeout was accepted.');
        } catch (\Throwable $e) {
            self::assertInstanceOf(InvalidValue::class, $e);
            // assertTraceHasNoSecret() would print the whole application (an argument of these frames), so the
            // arguments of the package's frames are checked one by one, without objects.
            $frames = array_filter(
                $e->getTrace(),
                static fn(array $frame): bool => ($frame['class'] ?? '') === YandexDiskServiceProvider::class,
            );
            self::assertContains('createDisk', array_column($frames, 'function'), 'The disk was not created by the provider.');

            foreach ($frames as $frame) {
                foreach ($frame['args'] ?? [] as $argument) {
                    if (\is_array($argument) || \is_string($argument)) {
                        self::assertStringNotContainsString(self::OTHER_TOKEN, print_r($argument, true), 'The token leaks through ' . $frame['function']);
                    }
                }
            }
        }
    }

    /**
     * @param Application $app
     */
    protected function defineScopedDisk($app): void
    {
        $app->make(Repository::class)->set('filesystems.disks.tenant', ['driver' => 'scoped', 'disk' => 'yandex', 'prefix' => 'tenants/1']);
    }

    #[DefineEnvironment('defineScopedDisk')]
    public function test_a_scoped_disk_stays_inside_its_prefix(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $http = $this->fakeHttp($this->link(self::UPLOAD_LINK, 'PUT'), new Response(201));

        $tenant = Storage::disk('tenant');
        $tenant->put('a.txt', 'a');

        self::assertStringContainsString('path=' . rawurlencode('app:/tenants/1/a.txt'), $http->sent[0]['request']->getUri()->getQuery());
        self::assertSame('app:/tenants/1/a.txt', $tenant->path('a.txt'));
    }

    /**
     * @param Application $app
     */
    protected function defineScopedDiskOverAPrefixedDisk($app): void
    {
        $app->make(Repository::class)->set('filesystems.disks.tenant', ['driver' => 'scoped', 'disk' => 'yandex', 'prefix' => '1']);
    }

    #[DefineEnvironment('defineScopedDiskOverAPrefixedDisk')]
    public function test_a_scoped_disk_over_a_prefixed_disk_nests_with_forward_slashes(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->config()->set('filesystems.disks.yandex.prefix', 'tenants');
        $this->fakeHttp();

        self::assertSame('app:/tenants/1/a.txt', Storage::disk('tenant')->path('a.txt'));
    }

    public function test_a_prefix_is_added_to_the_root_of_the_disk(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp();

        $disk = $this->yandexDisk(Storage::build(['driver' => 'yandex-disk', 'root' => 'disk:/Backups', 'prefix' => '/site/']));

        self::assertSame('disk:/Backups/site/db.sql', $disk->path('db.sql'));
    }

    public function test_a_prefix_cannot_leave_the_root(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp();

        $this->expectException(InvalidValue::class);

        Storage::build(['driver' => 'yandex-disk', 'prefix' => '../other']);
    }

    public function test_a_prefix_of_a_wrong_type_is_refused_clearly(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('prefix of the disk');

        Storage::build(['driver' => 'yandex-disk', 'prefix' => ['tenants']]);
    }

    public function test_a_read_only_disk_reads_but_does_not_write(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $http = $this->fakeHttp($this->fileMeta(), $this->link(self::DOWNLOAD_LINK, 'GET'), new Response(200, [], 'report'));

        $disk = Storage::build(['driver' => 'yandex-disk', 'read-only' => 'true']);

        self::assertFalse($disk->put('a.txt', 'a'));
        self::assertCount(0, $http->sent);
        self::assertSame('report', $disk->get('report.txt'));
    }

    public function test_paths_of_the_disk_use_forward_slashes_on_every_system(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp();

        $disk = $this->yandexDisk(Storage::disk('yandex'));

        self::assertSame('/', $disk->getConfig()['directory_separator'] ?? null);
        self::assertSame('app:/reports/a.txt', $disk->path('reports/a.txt'));
    }

    private function yandexDisk(Filesystem $disk): YandexDiskFilesystemAdapter
    {
        self::assertInstanceOf(YandexDiskFilesystemAdapter::class, $disk);

        return $disk;
    }

    /**
     * Metadata of a file (GET /v1/disk/resources): the adapter checks that a path is not a folder before reading.
     */
    private function fileMeta(): ResponseInterface
    {
        return self::answer(200, (string) file_get_contents(__DIR__ . '/../Fixtures/resources/file.json'));
    }

    /**
     * An answer of GET /upload or GET /download (docs-official/spec, Polygon 08.12.2026).
     */
    private function link(string $href, string $method): ResponseInterface
    {
        return self::answer(200, json_encode(['operation_id' => 'op1', 'href' => $href, 'method' => $method, 'templated' => false], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
    }
}
