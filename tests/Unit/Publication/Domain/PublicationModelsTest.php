<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Publication\Domain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Publication\Domain\PublicKey;
use Voyanara\YandexDisk\Publication\Domain\PublicResource;
use Voyanara\YandexDisk\Publication\Domain\PublishedResource;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;

/**
 * Published and public resources: docs-official/spec/20-publish-public-trash.md; Polygon 29-public-meta-no-token.json.
 */
final class PublicationModelsTest extends TestCase
{
    use AssertsNoSecretLeak;

    public function test_a_published_resource_hides_its_key_in_dumps(): void
    {
        $resource = new PublishedResource(
            Path::fromString('/a.txt'),
            ResourceType::File,
            'a.txt',
            PublicKey::fromString('cZSspRkccAmAs5a0TQD0E+5piJSbT+Np2DcQY82TFh46KmOmOrYWZXL7Q7SECRETKEY'),
            PublicKey::fromString('https://yadi.sk/i/rPMUvSECRETURL'),
            size: 18,
        );

        self::assertSame('a.txt', $resource->name);
        self::assertNoSecretLeak($resource, 'SECRETKEY');
        self::assertNoSecretLeak($resource, 'SECRETURL');
    }

    public function test_a_published_resource_rejects_an_empty_name(): void
    {
        $this->expectException(InvalidValue::class);

        new PublishedResource(Path::fromString('/a'), ResourceType::File, '', PublicKey::fromString('k'));
    }

    public function test_a_published_resource_rejects_a_negative_size(): void
    {
        $this->expectException(InvalidValue::class);

        new PublishedResource(Path::fromString('/a'), ResourceType::File, 'a', PublicKey::fromString('k'), size: -1);
    }

    public function test_a_public_resource(): void
    {
        $file = new PublicResource('/', ResourceType::File, 'a.txt', size: 18);
        $folder = new PublicResource('/bar', ResourceType::Folder, 'bar');

        self::assertFalse($file->isFolder());
        self::assertTrue($folder->isFolder());
    }

    /**
     * @return iterable<string, array{string, string, int|null}>
     */
    public static function broken_public_resources(): iterable
    {
        yield 'empty name' => ['/', '', null];
        yield 'relative path' => ['bar', 'bar', null];
        yield 'negative size' => ['/', 'a', -1];
    }

    #[DataProvider('broken_public_resources')]
    public function test_a_public_resource_checks_itself(string $path, string $name, ?int $size): void
    {
        $this->expectException(InvalidValue::class);

        new PublicResource($path, ResourceType::File, $name, size: $size);
    }
}
