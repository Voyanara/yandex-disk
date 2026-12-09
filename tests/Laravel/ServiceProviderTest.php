<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Laravel;

use Illuminate\Filesystem\FilesystemManager;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Voyanara\YandexDisk\Disk\Application\Operations;
use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Disk\Application\Trash;
use Voyanara\YandexDisk\Laravel\MissingToken;
use Voyanara\YandexDisk\Laravel\YandexDiskServiceProvider;
use Voyanara\YandexDisk\Publication\Application\Publications;
use Voyanara\YandexDisk\Publication\Application\PublicResources;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiError;
use Voyanara\YandexDisk\Shared\Application\NoRetry;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;
use Voyanara\YandexDisk\Tests\Support\FakeHttpClient;
use Voyanara\YandexDisk\YandexDisk;

final class ServiceProviderTest extends PackageTestCase
{
    use AssertsNoSecretLeak;

    public function test_the_application_boots_without_a_token(): void
    {
        self::assertTrue($this->application()->isBooted());
        self::assertInstanceOf(FilesystemManager::class, $this->application()->make('filesystem'));
    }

    public function test_resolving_the_client_without_a_token_names_the_variable(): void
    {
        $this->expectException(MissingToken::class);
        $this->expectExceptionMessage('YANDEX_DISK_TOKEN');

        $this->application()->make(YandexDisk::class);
    }

    public function test_an_empty_token_counts_as_missing(): void
    {
        $this->config()->set('yandex-disk.token', '');

        $this->expectException(MissingToken::class);

        $this->application()->make(YandexDisk::class);
    }

    public function test_a_token_of_a_wrong_type_is_refused_clearly(): void
    {
        $this->config()->set('yandex-disk.token', ['not', 'a', 'string']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('yandex-disk.token');

        $this->application()->make(YandexDisk::class);
    }

    public function test_a_malformed_token_is_refused_without_showing_it(): void
    {
        $this->config()->set('yandex-disk.token', "y0_secret token\n");
        $this->fakeHttp();

        try {
            $this->application()->make(YandexDisk::class);
            self::fail('A malformed token was accepted.');
        } catch (InvalidValue $e) {
            self::assertStringNotContainsString('y0_secret', $e->getMessage());
        }
    }

    public function test_the_client_is_a_singleton_built_on_the_bound_http_client(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $http = $this->fakeHttp(self::diskAnswer());

        $disk = $this->application()->make(YandexDisk::class);
        $info = $disk->info();

        self::assertSame($disk, $this->application()->make(YandexDisk::class));
        self::assertSame(270582939648, $info->totalSpace);
        self::assertSame('OAuth ' . self::TOKEN, $http->lastRequest()->getHeaderLine('Authorization'));
    }

    public function test_without_a_bound_http_client_the_sdk_picks_its_default(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);

        // Building the client sends nothing: no network here.
        self::assertInstanceOf(YandexDisk::class, $this->application()->make(YandexDisk::class));
    }

    public function test_an_http_client_binding_that_is_not_psr18_is_refused(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->application()->instance(YandexDiskServiceProvider::HTTP_CLIENT, new \stdClass());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(YandexDiskServiceProvider::HTTP_CLIENT);

        $this->application()->make(YandexDisk::class);
    }

    public function test_one_attempt_means_no_repetitions(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $http = $this->fakeHttp(self::answer(500, '{}'), self::diskAnswer());

        try {
            $this->application()->make(YandexDisk::class)->info();
            self::fail('The error was not reported.');
        } catch (ApiError) {
            self::assertCount(1, $http->sent);
        }
    }

    public function test_more_attempts_repeat_a_failed_reading_request(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->config()->set('yandex-disk.retry', ['attempts' => '2', 'base_delay' => '0.001', 'max_delay' => 0.001]);
        $http = $this->fakeHttp(self::answer(500, '{}'), self::diskAnswer());

        $this->application()->make(YandexDisk::class)->info();

        self::assertCount(2, $http->sent);
    }

    public function test_missing_retry_options_fall_back_to_the_defaults(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->config()->set('yandex-disk.retry');
        $this->config()->set('yandex-disk.operation_timeout');
        $this->fakeHttp(self::diskAnswer());

        self::assertSame(270582939648, $this->application()->make(YandexDisk::class)->info()->totalSpace);
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function badOptions(): iterable
    {
        yield 'attempts as text' => ['retry.attempts', 'three', 'yandex-disk.retry.attempts'];
        yield 'fractional attempts' => ['retry.attempts', 2.5, 'yandex-disk.retry.attempts'];
        yield 'no attempts' => ['retry.attempts', 0, 'attempt'];
        yield 'delay as text' => ['retry.base_delay', 'soon', 'yandex-disk.retry.base_delay'];
        yield 'timeout as a list' => ['operation_timeout', [600], 'yandex-disk.operation_timeout'];
        yield 'negative timeout' => ['operation_timeout', -1, 'timeout'];
    }

    #[DataProvider('badOptions')]
    public function test_a_bad_option_is_refused_clearly(string $key, mixed $value, string $message): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->config()->set('yandex-disk.' . $key, $value);
        $this->fakeHttp();

        try {
            $this->application()->make(YandexDisk::class);
            self::fail('A bad option was accepted.');
        } catch (InvalidArgumentException|InvalidValue $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function clientGroups(): iterable
    {
        yield 'Resources' => [Resources::class];
        yield 'Transfers' => [Transfers::class];
        yield 'Trash' => [Trash::class];
        yield 'Operations' => [Operations::class];
        yield 'Publications' => [Publications::class];
        yield 'PublicResources' => [PublicResources::class];
    }

    /**
     * @param class-string $group
     */
    #[DataProvider('clientGroups')]
    public function test_the_groups_are_resolved_lazily_through_the_client(string $group): void
    {
        $this->expectException(MissingToken::class);

        $this->application()->make($group);
    }

    /**
     * @param class-string $group
     */
    #[DataProvider('clientGroups')]
    public function test_the_groups_come_from_the_client_in_the_container(string $group): void
    {
        $this->application()->instance(YandexDisk::class, YandexDisk::create(self::TOKEN, new FakeHttpClient(), new NoRetry()));

        self::assertInstanceOf($group, $this->application()->make($group));
    }

    public function test_an_injected_group_talks_through_the_client_in_the_container(): void
    {
        $http = new FakeHttpClient(self::answer(404, '{"error": "DiskNotFoundError"}'));
        $this->application()->instance(YandexDisk::class, YandexDisk::create(self::TOKEN, $http, new NoRetry()));

        $exists = $this->application()->make(Resources::class)->exists('app:/report.pdf');

        self::assertFalse($exists);
        self::assertSame('OAuth ' . self::TOKEN, $http->lastRequest()->getHeaderLine('Authorization'));
    }

    public function test_operations_are_the_very_group_of_the_client(): void
    {
        $disk = YandexDisk::create(self::TOKEN, new FakeHttpClient(), new NoRetry());
        $this->application()->instance(YandexDisk::class, $disk);

        self::assertSame($disk->operations(), $this->application()->make(Operations::class));
    }

    public function test_the_resolved_client_does_not_show_the_token(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp();

        self::assertNoSecretLeak($this->application()->make(YandexDisk::class), self::TOKEN);
    }
}
