<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Laravel;

use Illuminate\Contracts\Console\Kernel;
use Nyholm\Psr7\Request;
use Symfony\Component\Console\Command\Command;
use Voyanara\YandexDisk\Tests\Support\FakeNetworkException;

final class StatusCommandTest extends PackageTestCase
{
    public function test_shows_the_space_and_limits_of_the_disk(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp(self::diskAnswer());

        [$exit, $output] = $this->runStatus();

        self::assertSame(Command::SUCCESS, $exit);
        self::assertMatchesRegularExpression('/Client\W+package config \(yandex-disk\.\*\)/', $output);
        self::assertMatchesRegularExpression('/Token\W+valid \(the Disk answered\)/', $output);
        self::assertMatchesRegularExpression('/Mode\W+application folder \(app:\/\)/', $output);
        // 270582939648 B = 252.0 GiB; 137563817553 B = 128.1 GiB; free 133019122095 B = 123.9 GiB
        self::assertMatchesRegularExpression('/Total space\W+252\.0 GiB \(270582939648 bytes\)/', $output);
        self::assertMatchesRegularExpression('/Used space\W+128\.1 GiB \(137563817553 bytes\)/', $output);
        self::assertMatchesRegularExpression('/Free space\W+123\.9 GiB \(133019122095 bytes\)/', $output);
        self::assertMatchesRegularExpression('/Max file size\W+50\.0 GiB \(53687091200 bytes\)/', $output);
        self::assertMatchesRegularExpression('/Trash size\W+0 B \(0 bytes\)/', $output);
        $this->assertNoTokenIn($output);
    }

    public function test_shows_the_full_disk_mode_and_unknown_limits(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->config()->set('yandex-disk.root', 'disk:/Backups');
        $this->fakeHttp(self::answer(200, '{"total_space": 1536, "used_space": 1048576}'));

        [$exit, $output] = $this->runStatus();

        self::assertSame(Command::SUCCESS, $exit);
        self::assertMatchesRegularExpression('/Mode\W+full Disk \(disk:\/Backups\)/', $output);
        self::assertMatchesRegularExpression('/Total space\W+1\.5 KiB \(1536 bytes\)/', $output);
        self::assertMatchesRegularExpression('/Used space\W+1\.0 MiB \(1048576 bytes\)/', $output);
        self::assertMatchesRegularExpression('/Free space\W+0 B \(0 bytes\)/', $output);
        self::assertMatchesRegularExpression('/Max file size\W+unknown/', $output);
        self::assertMatchesRegularExpression('/Trash size\W+unknown/', $output);
    }

    public function test_an_upper_case_scheme_of_the_root_is_the_application_folder(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->config()->set('yandex-disk.root', 'APP:/');
        $this->fakeHttp(self::diskAnswer());

        [$exit, $output] = $this->runStatus();

        self::assertSame(Command::SUCCESS, $exit);
        self::assertMatchesRegularExpression('/Mode\W+application folder \(app:\/\)/', $output);
    }

    public function test_fails_clearly_on_a_root_with_dot_dot(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->config()->set('yandex-disk.root', 'app:/a/../b');
        $http = $this->fakeHttp();

        [$exit, $output] = $this->runStatus();

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('Invalid Disk path', $output);
        self::assertCount(0, $http->sent);
    }

    public function test_a_forbidden_answer_hints_at_the_disk_info_right(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp(self::answer(403, '{"error":"ForbiddenError","description":"Forbidden.","message":"Нет доступа."}'));

        [$exit, $output] = $this->runStatus();

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('HTTP 403', $output);
        self::assertStringContainsString('cloud_api:disk.info', $output);
        $this->assertNoTokenIn($output);
    }

    public function test_fails_clearly_without_a_token(): void
    {
        [$exit, $output] = $this->runStatus();

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('YANDEX_DISK_TOKEN', $output);
    }

    public function test_fails_clearly_on_a_malformed_token_without_showing_it(): void
    {
        $this->config()->set('yandex-disk.token', 'y0_bad token');
        $this->fakeHttp();

        [$exit, $output] = $this->runStatus();

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('Invalid access token', $output);
        self::assertStringNotContainsString('y0_bad', $output);
    }

    public function test_fails_clearly_when_the_token_is_rejected(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp(self::answer(401, (string) file_get_contents(__DIR__ . '/../Fixtures/errors/401-unauthorized.json')));

        [$exit, $output] = $this->runStatus();

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('HTTP 401', $output);
        self::assertStringContainsString('get a new token', $output);
        $this->assertNoTokenIn($output);
    }

    public function test_fails_clearly_on_a_network_error(): void
    {
        $this->config()->set('yandex-disk.token', self::TOKEN);
        $this->fakeHttp(new FakeNetworkException(new Request('GET', 'https://cloud-api.yandex.net/v1/disk', ['Authorization' => 'OAuth ' . self::TOKEN])));

        [$exit, $output] = $this->runStatus();

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('Network error', $output);
        $this->assertNoTokenIn($output);
    }

    /**
     * @return array{int, string}
     */
    private function runStatus(): array
    {
        $kernel = $this->application()->make(Kernel::class);
        $exit = $kernel->call('yandex-disk:status');

        return [$exit, $kernel->output()];
    }

    private function assertNoTokenIn(string $output): void
    {
        self::assertStringNotContainsString(self::TOKEN, $output);
        self::assertStringNotContainsString(substr(self::TOKEN, -4), $output, 'The end of the token is shown.');
        self::assertStringNotContainsString(substr(self::TOKEN, 0, 8), $output, 'The start of the token is shown.');
    }
}
