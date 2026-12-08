<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Disk\Domain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\DiskInfo;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

final class DiskInfoTest extends TestCase
{
    public function test_free_space_is_total_minus_used(): void
    {
        // used_space includes the Trash (docs-official/spec/90-objects.md, Disk).
        $info = new DiskInfo(totalSpace: 1000, usedSpace: 300, trashSize: 100);

        self::assertSame(700, $info->freeSpace());
    }

    public function test_free_space_is_never_negative(): void
    {
        // An account over its quota after a paid plan ended: used is larger than total.
        self::assertSame(0, new DiskInfo(totalSpace: 1000, usedSpace: 1500, trashSize: 0)->freeSpace());
    }

    public function test_trash_size_may_be_unknown(): void
    {
        self::assertNull(new DiskInfo(totalSpace: 1000, usedSpace: 300)->trashSize);
    }

    /**
     * @return iterable<string, array{int, int, int|null, int|null, int|null}>
     */
    public static function negative_sizes(): iterable
    {
        yield 'total' => [-1, 0, 0, null, null];
        yield 'used' => [0, -1, 0, null, null];
        yield 'trash' => [0, 0, -1, null, null];
        yield 'max file size' => [0, 0, 0, -1, null];
        yield 'paid max file size' => [0, 0, 0, null, -1];
    }

    #[DataProvider('negative_sizes')]
    public function test_rejects_negative_sizes(int $total, int $used, ?int $trash, ?int $maxFile, ?int $paidMaxFile): void
    {
        $this->expectException(InvalidValue::class);

        new DiskInfo($total, $used, $trash, $maxFile, $paidMaxFile);
    }
}
