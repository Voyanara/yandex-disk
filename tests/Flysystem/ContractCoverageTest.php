<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Flysystem;

use League\Flysystem\AdapterTestUtilities\FilesystemAdapterTestCase;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * FilesystemAdapterTestCase marks its tests with docblocks that PHPUnit 12+ ignores: a test of the contract that is
 * not declared again with attributes in YandexDiskAdapterTest would silently never run.
 */
final class ContractCoverageTest extends TestCase
{
    /** The number of tests in league/flysystem-adapter-test-utilities 3.30; more after an update is fine. */
    private const int CONTRACT_TESTS = 49;

    public function test_every_contract_test_is_declared_again_with_attributes(): void
    {
        $missing = [];
        $tests = 0;
        foreach ($this->contractMethods() as $method) {
            $doc = (string) $method->getDocComment();
            $expected = array_filter([
                Test::class => str_contains($doc, '@test'),
                DataProvider::class => str_contains($doc, '@dataProvider'),
                After::class => str_contains($doc, '@after'),
            ]);
            if ($expected === []) {
                continue;
            }

            $tests += isset($expected[Test::class]) ? 1 : 0;
            $own = new ReflectionMethod(YandexDiskAdapterTest::class, $method->getName());
            foreach (array_keys($expected) as $attribute) {
                if ($own->getDeclaringClass()->getName() !== YandexDiskAdapterTest::class || $own->getAttributes($attribute) === []) {
                    $missing[] = $method->getName() . ' needs #[' . substr($attribute, (int) strrpos($attribute, '\\') + 1) . ']';
                }
            }
        }

        self::assertGreaterThanOrEqual(self::CONTRACT_TESTS, $tests, 'The docblock tests of the contract were not found.');
        self::assertSame([], $missing);
    }

    /**
     * @return list<ReflectionMethod>
     */
    private function contractMethods(): array
    {
        return array_values(array_filter(
            new ReflectionClass(FilesystemAdapterTestCase::class)->getMethods(ReflectionMethod::IS_PUBLIC),
            static fn(ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === FilesystemAdapterTestCase::class,
        ));
    }
}
