<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

/**
 * Module boundaries, checked by PHPStan through phpat.
 *
 * Modules: Shared (common kernel), Disk (own Disk), Publication (publishing and public links).
 * Testing, Flysystem and Laravel are outer adapters: modules never know about them.
 */
final class ArchitectureTest
{
    private const string ROOT = 'Voyanara\YandexDisk';

    public function test_domain_does_not_depend_on_outer_layers_or_io(): Rule
    {
        return PHPat::rule()
            ->classes(...$this->layer('Domain'))
            ->shouldNotDependOn()
            ->classes(...[
                ...$this->layer('Application'),
                ...$this->layer('Infrastructure'),
                ...$this->adapters(),
                Selector::inNamespace('Psr'),
                Selector::inNamespace('Http'),
                Selector::inNamespace('GuzzleHttp'),
                Selector::inNamespace('League'),
                Selector::inNamespace('Illuminate'),
            ]);
    }

    public function test_application_does_not_depend_on_infrastructure_or_http(): Rule
    {
        return PHPat::rule()
            ->classes(...$this->layer('Application'))
            ->shouldNotDependOn()
            ->classes(...[
                ...$this->layer('Infrastructure'),
                ...$this->adapters(),
                Selector::inNamespace('Psr\Http'),
                Selector::inNamespace('Http'),
                Selector::inNamespace('GuzzleHttp'),
                Selector::inNamespace('League'),
                Selector::inNamespace('Illuminate'),
            ]);
    }

    public function test_modules_do_not_depend_on_adapters_or_frameworks(): Rule
    {
        return PHPat::rule()
            ->classes(...$this->modules())
            ->shouldNotDependOn()
            ->classes(...[
                ...$this->adapters(),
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
     * @return list<\PHPat\Selector\SelectorInterface>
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
     * @return list<\PHPat\Selector\SelectorInterface>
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
     * @return list<\PHPat\Selector\SelectorInterface>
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
