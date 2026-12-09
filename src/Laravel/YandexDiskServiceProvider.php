<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Laravel;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Arr;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use League\Flysystem\Filesystem;
use League\Flysystem\ReadOnly\ReadOnlyFilesystemAdapter;
use LogicException;
use Psr\Http\Client\ClientInterface;
use Voyanara\YandexDisk\Disk\Application\Operations;
use Voyanara\YandexDisk\Disk\Application\Resources;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Disk\Application\Trash;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Flysystem\YandexDiskAdapter;
use Voyanara\YandexDisk\Laravel\Console\StatusCommand;
use Voyanara\YandexDisk\Publication\Application\Publications;
use Voyanara\YandexDisk\Publication\Application\PublicResources;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\YandexDisk;

/**
 * Laravel bridge, registered by package auto-discovery.
 *
 * - {@see YandexDisk} is a singleton built on first use from config/yandex-disk.php; the application boots without
 *   a token, resolving the client without one throws {@see MissingToken}.
 * - Resources, Transfers, Trash, Operations, Publications and PublicResources are injectable: they are the groups of
 *   that singleton.
 * - A PSR-18 client of your own (a proxy, other timeouts, Symfony HttpClient): bind it under the name
 *   {@see self::HTTP_CLIENT}, e.g. `$this->app->bind('yandex-disk.http_client', fn () => new Psr18Client())`;
 *   otherwise the SDK picks Guzzle with timeouts suited to large files, or a discovered client.
 * - Storage driver "yandex-disk" with the options token, root and trash (each falls back to the package config),
 *   and Laravel's prefix (scoped disks) and read-only (needs league/flysystem-read-only, as for any Laravel disk);
 *   the disk "yandex" is added to filesystems.disks unless the application has one under that name.
 */
final class YandexDiskServiceProvider extends ServiceProvider
{
    /** Container binding of an optional PSR-18 client for the SDK. */
    public const string HTTP_CLIENT = 'yandex-disk.http_client';

    private const string CONFIG = __DIR__ . '/../../config/yandex-disk.php';

    /** Options of a disk that Flysystem itself understands (the same list as Laravel's FilesystemManager). */
    private const array FLYSYSTEM_OPTIONS = ['directory_visibility', 'disable_asserts', 'retain_visibility', 'temporary_url', 'url', 'visibility'];

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG, 'yandex-disk');

        $this->app->singleton(YandexDisk::class, fn(Container $app): YandexDisk => $this->connect($app, null));

        $this->app->bind(Resources::class, static fn(Container $app): Resources => $app->make(YandexDisk::class)->resources());
        $this->app->bind(Transfers::class, static fn(Container $app): Transfers => $app->make(YandexDisk::class)->transfers());
        $this->app->bind(Trash::class, static fn(Container $app): Trash => $app->make(YandexDisk::class)->trash());
        $this->app->bind(Operations::class, static fn(Container $app): Operations => $app->make(YandexDisk::class)->operations());
        $this->app->bind(Publications::class, static fn(Container $app): Publications => $app->make(YandexDisk::class)->publications());
        $this->app->bind(PublicResources::class, static fn(Container $app): PublicResources => $app->make(YandexDisk::class)->publicResources());

        $this->booting(function (): void {
            $config = $this->app->make(Repository::class);
            if (!$config->has('filesystems.disks.yandex')) {
                // Laravel joins prefixes of scoped disks with directory_separator ?? DIRECTORY_SEPARATOR (a backslash on Windows).
                $config->set('filesystems.disks.yandex', ['driver' => 'yandex-disk', 'directory_separator' => '/']);
            }
        });
    }

    public function boot(): void
    {
        // A first-class callable is not rebound to the manager by extend(), unlike a closure.
        $this->callAfterResolving('filesystem', fn(FilesystemManager $filesystem): FilesystemManager => $filesystem->extend('yandex-disk', $this->createDisk(...)));

        if ($this->app->runningInConsole()) {
            $this->publishes([self::CONFIG => $this->app->configPath('yandex-disk.php')], 'yandex-disk-config');
            $this->commands([StatusCommand::class]);
        }
    }

    /**
     * The Storage driver "yandex-disk".
     *
     * @param array<array-key, mixed> $config options of the disk from config/filesystems.php
     *
     * @throws MissingToken             when neither the disk nor the package has a token
     * @throws InvalidArgumentException for an option of a wrong type
     * @throws InvalidValue             for a malformed token, root or prefix
     * @throws LogicException           for "read-only" without league/flysystem-read-only
     */
    private function createDisk(Container $app, #[\SensitiveParameter] array $config): YandexDiskFilesystemAdapter
    {
        $settings = new Settings($app->make(Repository::class));
        $token = Settings::tokenOfDisk($config['token'] ?? null);

        // A token of its own makes a separate client with the same settings; the singleton is not needed for it,
        // so a disk works even when the package token is absent or malformed.
        $client = $token === null || $settings->isPackageToken($token)
            ? $app->make(YandexDisk::class)
            : $this->connect($app, $token);

        // Laravel applies "prefix" (scoped disks) and "read-only" only to its own drivers, so they are applied here.
        // The prefix becomes part of the root: the adapter, path() and the root guard of deleteDirectory() agree.
        $root = Path::fromString($settings->root($config['root'] ?? null))->child($settings->prefix($config['prefix'] ?? null));
        $adapter = new YandexDiskAdapter($client->resources(), $client->transfers(), $root, $settings->trash($config['trash'] ?? null));
        if ($settings->readOnly($config['read-only'] ?? null)) {
            // An optional package, as for Laravel's own disks; without it PHP would only say "class not found".
            if (!class_exists(ReadOnlyFilesystemAdapter::class)) {
                throw new LogicException('The "read-only" option of a Yandex Disk disk needs league/flysystem-read-only: composer require league/flysystem-read-only');
            }
            $adapter = new ReadOnlyFilesystemAdapter($adapter);
        }

        return new YandexDiskFilesystemAdapter(
            new Filesystem($adapter, Arr::only($config, self::FLYSYSTEM_OPTIONS)),
            $adapter,
            // Without the token (the adapter keeps its config, and dd(Storage::disk('yandex')) would show it) and the
            // prefix (already in the root). Disk paths use "/" on every system, Windows included.
            ['root' => $root->value, 'directory_separator' => '/'] + Arr::except($config, ['token', 'prefix']),
            $client,
        );
    }

    /**
     * @param string|null $token null for the token of the package config
     *
     * @throws MissingToken             when there is no token
     * @throws InvalidArgumentException for an option of a wrong type
     * @throws InvalidValue             for a malformed token or a negative operation timeout
     */
    private function connect(Container $app, #[\SensitiveParameter] ?string $token): YandexDisk
    {
        $settings = new Settings($app->make(Repository::class));

        return YandexDisk::create(
            $token ?? $settings->token() ?? throw MissingToken::inConfig(),
            $this->httpClient($app),
            $settings->retry(),
            null,
            $settings->operationTimeout(),
        );
    }

    private function httpClient(Container $app): ?ClientInterface
    {
        if (!$app->bound(self::HTTP_CLIENT)) {
            return null;
        }

        $client = $app->make(self::HTTP_CLIENT);
        if (!$client instanceof ClientInterface) {
            throw new LogicException(\sprintf('The binding %s must be a PSR-18 client (%s), %s given.', self::HTTP_CLIENT, ClientInterface::class, get_debug_type($client)));
        }

        return $client;
    }
}
