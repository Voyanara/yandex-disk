<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Disk\Domain;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\DiskResource;
use Voyanara\YandexDisk\Disk\Domain\MediaType;
use Voyanara\YandexDisk\Disk\Domain\OperationStatus;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Resource object: docs-official/spec/90-objects.md, Resource. Media types: spec/10-files.md, "media_type".
 */
final class DiskResourceTest extends TestCase
{
    public function test_a_file(): void
    {
        $file = $this->resource(ResourceType::File, size: 18);

        self::assertTrue($file->isFile());
        self::assertFalse($file->isFolder());
        self::assertSame(18, $file->size);
    }

    public function test_a_folder(): void
    {
        $folder = $this->resource(ResourceType::Folder);

        self::assertTrue($folder->isFolder());
        self::assertFalse($folder->isFile());
        self::assertNull($folder->size);
    }

    public function test_rejects_a_negative_size(): void
    {
        $this->expectException(InvalidValue::class);

        $this->resource(ResourceType::File, size: -1);
    }

    public function test_rejects_an_empty_name(): void
    {
        $this->expectException(InvalidValue::class);

        new DiskResource(Path::fromString('/a'), ResourceType::File, '', new DateTimeImmutable(), new DateTimeImmutable());
    }

    public function test_resource_types_use_the_api_values(): void
    {
        self::assertSame(ResourceType::Folder, ResourceType::from('dir'));
        self::assertSame(ResourceType::File, ResourceType::from('file'));
    }

    public function test_unknown_media_types_read_as_unknown(): void
    {
        self::assertSame(MediaType::Document, MediaType::fromApi('document'));
        self::assertSame(MediaType::DiskImage, MediaType::fromApi('diskimage'));
        self::assertSame(MediaType::Unknown, MediaType::fromApi('unknown'));
        self::assertSame(MediaType::Unknown, MediaType::fromApi('hologram'));
    }

    public function test_media_types_cover_the_documented_values(): void
    {
        $documented = ['audio', 'backup', 'book', 'compressed', 'data', 'development', 'diskimage', 'document', 'encoded',
            'executable', 'flash', 'font', 'image', 'settings', 'spreadsheet', 'text', 'unknown', 'video', 'web'];

        self::assertSame($documented, array_map(static fn(MediaType $type): string => $type->value, MediaType::cases()));
    }

    public function test_operation_statuses_use_the_api_values(): void
    {
        self::assertSame(OperationStatus::Success, OperationStatus::from('success'));
        self::assertSame(OperationStatus::Failed, OperationStatus::from('failed'));
        self::assertSame(OperationStatus::InProgress, OperationStatus::from('in-progress'));
        self::assertTrue(OperationStatus::Success->isFinished());
        self::assertTrue(OperationStatus::Failed->isFinished());
        self::assertFalse(OperationStatus::InProgress->isFinished());
    }

    private function resource(ResourceType $type, ?int $size = null): DiskResource
    {
        $time = new DateTimeImmutable('2026-12-08T22:48:12+00:00');

        return new DiskResource(Path::fromString('/a'), $type, 'a', $time, $time, size: $size);
    }
}
