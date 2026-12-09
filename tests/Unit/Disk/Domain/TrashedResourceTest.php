<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Disk\Domain;

use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Disk\Domain\TrashedResource;
use Voyanara\YandexDisk\Disk\Domain\TrashPath;
use Voyanara\YandexDisk\Disk\Domain\TrashSort;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Trash items: docs-official/spec/20-publish-public-trash.md, "Корзина"; Polygon 25-trash-item.json.
 */
final class TrashedResourceTest extends TestCase
{
    public function test_a_folder_in_the_trash(): void
    {
        $item = new TrashedResource(TrashPath::fromString('trash:/dir-moved_3721452'), ResourceType::Folder, 'dir-moved', originPath: 'disk:/probe/dir-moved');

        self::assertTrue($item->isFolder());
        self::assertSame('trash:/dir-moved_3721452', $item->path->value);
        self::assertSame('disk:/probe/dir-moved', $item->originPath);
    }

    public function test_a_file_is_not_a_folder(): void
    {
        self::assertFalse(new TrashedResource(TrashPath::fromString('/a_1'), ResourceType::File, 'a', size: 3)->isFolder());
    }

    public function test_rejects_an_empty_name(): void
    {
        $this->expectException(InvalidValue::class);

        new TrashedResource(TrashPath::fromString('/a_1'), ResourceType::File, '');
    }

    public function test_rejects_a_negative_size(): void
    {
        $this->expectException(InvalidValue::class);

        new TrashedResource(TrashPath::fromString('/a_1'), ResourceType::File, 'a', size: -1);
    }

    public function test_trash_sorts_only_by_deletion_and_creation(): void
    {
        self::assertSame(['deleted', '-deleted', 'created', '-created'], array_map(static fn(TrashSort $sort): string => $sort->value, TrashSort::cases()));
    }
}
