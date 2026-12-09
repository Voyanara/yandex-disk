<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Laravel;

use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Laravel\Facades\YandexDisk as YandexDiskFacade;
use Voyanara\YandexDisk\Laravel\MissingToken;
use Voyanara\YandexDisk\YandexDisk;

final class FacadeTest extends PackageTestCase
{
    public function test_the_facade_calls_the_singleton(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $http = $this->fakeHttp(self::diskAnswer());

        $info = YandexDiskFacade::info();

        self::assertSame(53687091200, $info->maxFileSize);
        self::assertSame('https://cloud-api.yandex.net/v1/disk', (string) $http->lastRequest()->getUri());
        self::assertSame($this->application()->make(YandexDisk::class), YandexDiskFacade::getFacadeRoot());
    }

    public function test_the_facade_gives_the_groups(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp();

        self::assertInstanceOf(Resources::class, YandexDiskFacade::resources());
    }

    public function test_the_facade_without_a_token_reports_it(): void
    {
        $this->expectException(MissingToken::class);

        YandexDiskFacade::resources();
    }
}
