<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Selector\SelectorInterface;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

/**
 * Module boundaries, checked by PHPStan through phpat.
 *
 * Modules: Shared (common kernel), Disk (own Disk), Publication (publishing and public links).
 * The root class YandexDisk assembles them; Testing, Flysystem and Laravel are outer adapters.
 * Modules never know about the root class or the adapters.
 */
final class ArchitectureTest
{
    private const string ROOT = 'Voyanara\YandexDisk';

    public function test_shared_domain_depends_only_on_itself(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT . '\Shared\Domain'))
            ->canOnlyDependOn()
            ->classes(Selector::inNamespace(self::ROOT . '\Shared\Domain'));
    }

    public function test_disk_domain_depends_only_on_domain_code(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT . '\Disk\Domain'))
            ->canOnlyDependOn()
            ->classes(
                Selector::inNamespace(self::ROOT . '\Shared\Domain'),
                Selector::inNamespace(self::ROOT . '\Disk\Domain'),
            );
    }

    public function test_publication_domain_depends_only_on_domain_code(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT . '\Publication\Domain'))
            ->canOnlyDependOn()
            ->classes(
                Selector::inNamespace(self::ROOT . '\Shared\Domain'),
                Selector::inNamespace(self::ROOT . '\Disk\Domain'),
                Selector::inNamespace(self::ROOT . '\Publication\Domain'),
            );
    }

    /**
     * Application interfaces may use PSR-7 streams (upload and download bodies), but not HTTP requests,
     * responses, clients or factories: those belong to Infrastructure.
     */
    public function test_application_does_not_depend_on_infrastructure_or_http(): Rule
    {
        return PHPat::rule()
            ->classes(...$this->layer('Application'))
            ->shouldNotDependOn()
            ->classes(...[
                ...$this->layer('Infrastructure'),
                ...$this->adapters(),
                Selector::inNamespace('Psr\Http\Client'),
                Selector::classname(\Psr\Http\Message\MessageInterface::class),
                Selector::classname(\Psr\Http\Message\RequestInterface::class),
                Selector::classname(\Psr\Http\Message\ResponseInterface::class),
                Selector::classname(\Psr\Http\Message\ServerRequestInterface::class),
                Selector::classname(\Psr\Http\Message\UriInterface::class),
                Selector::classname(\Psr\Http\Message\RequestFactoryInterface::class),
                Selector::classname(\Psr\Http\Message\ResponseFactoryInterface::class),
                Selector::classname(\Psr\Http\Message\UriFactoryInterface::class),
                Selector::inNamespace('Http'),
                Selector::inNamespace('GuzzleHttp'),
                Selector::inNamespace('League'),
                Selector::inNamespace('Illuminate'),
            ]);
    }

    public function test_modules_do_not_depend_on_the_root_class_adapters_or_frameworks(): Rule
    {
        return PHPat::rule()
            ->classes(...$this->modules())
            ->shouldNotDependOn()
            ->classes(...[
                ...$this->adapters(),
                Selector::classname(self::ROOT . '\YandexDisk'),
                Selector::inNamespace('League'),
                Selector::inNamespace('Illuminate'),
            ]);
    }

    public function test_shared_kernel_does_not_know_the_modules(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT . '\Shared'))
            ->shouldNotDependOn()
            ->classes(
                Selector::inNamespace(self::ROOT . '\Disk'),
                Selector::inNamespace(self::ROOT . '\Publication'),
            );
    }

    public function test_disk_does_not_know_publication(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT . '\Disk'))
            ->shouldNotDependOn()
            ->classes(Selector::inNamespace(self::ROOT . '\Publication'));
    }

    public function test_publication_uses_only_the_disk_domain(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT . '\Publication'))
            ->shouldNotDependOn()
            ->classes(
                Selector::inNamespace(self::ROOT . '\Disk\Application'),
                Selector::inNamespace(self::ROOT . '\Disk\Infrastructure'),
            );
    }

    public function test_testing_and_flysystem_use_only_public_api(): Rule
    {
        return PHPat::rule()
            ->classes(
                Selector::inNamespace(self::ROOT . '\Testing'),
                Selector::inNamespace(self::ROOT . '\Flysystem'),
            )
            ->shouldNotDependOn()
            ->classes(...[
                ...$this->layer('Infrastructure'),
                Selector::inNamespace(self::ROOT . '\Laravel'),
                Selector::inNamespace('Illuminate'),
            ]);
    }

    /**
     * The Laravel bridge builds everything through the root class YandexDisk and the Flysystem adapter.
     */
    public function test_laravel_uses_only_public_api(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace(self::ROOT . '\Laravel'))
            ->shouldNotDependOn()
            ->classes(...[
                ...$this->layer('Infrastructure'),
                Selector::inNamespace(self::ROOT . '\Testing'),
            ]);
    }

    /**
     * @return list<SelectorInterface>
     */
    private function modules(): array
    {
        return [
            Selector::inNamespace(self::ROOT . '\Shared'),
            Selector::inNamespace(self::ROOT . '\Disk'),
            Selector::inNamespace(self::ROOT . '\Publication'),
        ];
    }

    /**
     * @return list<SelectorInterface>
     */
    private function layer(string $layer): array
    {
        return [
            Selector::inNamespace(self::ROOT . '\Shared\\' . $layer),
            Selector::inNamespace(self::ROOT . '\Disk\\' . $layer),
            Selector::inNamespace(self::ROOT . '\Publication\\' . $layer),
        ];
    }

    /**
     * @return list<SelectorInterface>
     */
    private function adapters(): array
    {
        return [
            Selector::inNamespace(self::ROOT . '\Testing'),
            Selector::inNamespace(self::ROOT . '\Flysystem'),
            Selector::inNamespace(self::ROOT . '\Laravel'),
        ];
    }
}
