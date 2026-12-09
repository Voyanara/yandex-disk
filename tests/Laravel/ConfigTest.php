<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Laravel;

use Illuminate\Support\ServiceProvider;
use Voyanara\YandexDisk\Laravel\YandexDiskServiceProvider;

final class ConfigTest extends PackageTestCase
{
    private const array VARIABLES = [
        'YANDEX_DISK_TOKEN',
        'YANDEX_DISK_ROOT',
        'YANDEX_DISK_TRASH',
        'YANDEX_DISK_RETRY_ATTEMPTS',
        'YANDEX_DISK_RETRY_BASE_DELAY',
        'YANDEX_DISK_RETRY_MAX_DELAY',
        'YANDEX_DISK_OPERATION_TIMEOUT',
    ];

    /** @var array<string, array{server: mixed, env: mixed, putenv: string|false}> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::VARIABLES as $name) {
            $this->saved[$name] = ['server' => $_SERVER[$name] ?? null, 'env' => $_ENV[$name] ?? null, 'putenv' => getenv($name)];
            $this->setVariable($name, null);
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->saved as $name => $saved) {
            unset($_SERVER[$name], $_ENV[$name]);
            if ($saved['server'] !== null) {
                $_SERVER[$name] = $saved['server'];
            }

            if ($saved['env'] !== null) {
                $_ENV[$name] = $saved['env'];
            }

            putenv($saved['putenv'] === false ? $name : $name . '=' . $saved['putenv']);
        }
    }

    public function test_the_package_config_has_safe_defaults(): void
    {
        self::assertSame(
            [
                'token' => null,
                'root' => 'app:/',
                'trash' => false,
                'retry' => ['attempts' => 3, 'base_delay' => 0.5, 'max_delay' => 30],
                'operation_timeout' => 600,
            ],
            $this->packageConfig(),
        );
    }

    public function test_the_package_config_reads_the_environment(): void
    {
        $this->setVariable('YANDEX_DISK_TOKEN', self::TOKEN);
        $this->setVariable('YANDEX_DISK_ROOT', 'disk:/Backups');
        $this->setVariable('YANDEX_DISK_TRASH', 'true');
        $this->setVariable('YANDEX_DISK_RETRY_ATTEMPTS', '5');
        $this->setVariable('YANDEX_DISK_RETRY_BASE_DELAY', '1.5');
        $this->setVariable('YANDEX_DISK_RETRY_MAX_DELAY', '60');
        $this->setVariable('YANDEX_DISK_OPERATION_TIMEOUT', '120');

        self::assertSame(
            [
                'token' => self::TOKEN,
                'root' => 'disk:/Backups',
                'trash' => true,
                'retry' => ['attempts' => '5', 'base_delay' => '1.5', 'max_delay' => '60'],
                'operation_timeout' => '120',
            ],
            $this->packageConfig(),
        );
    }

    public function test_the_provider_merges_the_package_config_under_the_application_values(): void
    {
        $this->config()->set('yandex-disk', ['root' => 'disk:/Mine']);

        new YandexDiskServiceProvider($this->application())->register();

        self::assertSame('disk:/Mine', $this->config()->get('yandex-disk.root'));
        self::assertFalse($this->config()->get('yandex-disk.trash'));
        self::assertSame(600, $this->config()->get('yandex-disk.operation_timeout'));
    }

    public function test_the_config_file_is_publishable_under_its_own_tag(): void
    {
        $paths = ServiceProvider::pathsToPublish(YandexDiskServiceProvider::class, 'yandex-disk-config');

        self::assertCount(1, $paths);
        self::assertSame(realpath(__DIR__ . '/../../config/yandex-disk.php'), realpath((string) array_key_first($paths)));
        self::assertSame($this->application()->configPath('yandex-disk.php'), array_values($paths)[0]);
    }

    public function test_composer_registers_the_provider_and_the_facade_for_auto_discovery(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../../composer.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        self::assertIsArray($composer['extra'] ?? null);

        self::assertSame(
            [
                'providers' => [YandexDiskServiceProvider::class],
                'aliases' => ['YandexDisk' => \Voyanara\YandexDisk\Laravel\Facades\YandexDisk::class],
            ],
            $composer['extra']['laravel'] ?? null,
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private function packageConfig(): array
    {
        $config = require __DIR__ . '/../../config/yandex-disk.php';
        self::assertIsArray($config);

        return $config;
    }

    private function setVariable(string $name, ?string $value): void
    {
        if ($value === null) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);

            return;
        }

        $_SERVER[$name] = $value;
        $_ENV[$name] = $value;
        putenv($name . '=' . $value);
    }
}
