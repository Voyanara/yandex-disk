<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Laravel;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Nyholm\Psr7\Response;
use Orchestra\Testbench\TestCase;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use Voyanara\YandexDisk\Laravel\YandexDiskServiceProvider;
use Voyanara\YandexDisk\Tests\Support\FakeHttpClient;

/**
 * A Laravel application with the package provider and no network: the token of the developer's environment is
 * cleared, requests are sent once (no pauses) and fakeHttp() answers them from a queue.
 */
abstract class PackageTestCase extends TestCase
{
    protected const string TOKEN = 'y0_AgAAAAAAlaravelTOKENvalue0123456789abc';

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [YandexDiskServiceProvider::class];
    }

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        $config = $app->make(Repository::class);
        $config->set('yandex-disk.token');
        $config->set('yandex-disk.retry.attempts', 1);
    }

    protected function application(): Application
    {
        self::assertInstanceOf(Application::class, $this->app);

        return $this->app;
    }

    protected function config(): Repository
    {
        return $this->application()->make(Repository::class);
    }

    protected function fakeHttp(ResponseInterface|Throwable ...$answers): FakeHttpClient
    {
        $http = new FakeHttpClient(...$answers);
        $this->application()->instance(YandexDiskServiceProvider::HTTP_CLIENT, $http);

        return $http;
    }

    /**
     * GET /v1/disk of the Polygon run of 08.12.2026 (personal fields masked).
     */
    protected static function diskAnswer(): ResponseInterface
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) file_get_contents(__DIR__ . '/../Fixtures/disk/disk.json'));
    }

    protected static function answer(int $status, string $body): ResponseInterface
    {
        return new Response($status, ['Content-Type' => 'application/json'], $body);
    }
}
