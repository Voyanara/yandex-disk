<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Space and limits of the Disk (GET /v1/disk). Sizes are in bytes.
 */
final readonly class DiskInfo
{
    /**
     * @param int                     $totalSpace      the whole Disk
     * @param int                     $usedSpace       used space, the Trash included
     * @param int|null                $trashSize       space taken by the Trash, null when the answer has no such field
     * @param int|null                $maxFileSize     the largest file the account may upload (only in Swagger and the
     *                                                 live API: 50 GiB on a free account on 08.12.2026)
     * @param int|null                $paidMaxFileSize the largest file with a paid plan
     * @param bool|null               $isPaid          whether the account has a paid plan
     * @param array<string, string>   $systemFolders   system folders by purpose: "downloads", "applications", …
     * @param array<array-key, mixed> $extra           every other field of the answer, as sent; it includes "user"
     *                                                 (login, uid, display name, country) — keep it out of logs
     *
     * @throws InvalidValue for a negative size
     */
    public function __construct(
        public int $totalSpace,
        public int $usedSpace,
        public ?int $trashSize = null,
        public ?int $maxFileSize = null,
        public ?int $paidMaxFileSize = null,
        public ?bool $isPaid = null,
        public array $systemFolders = [],
        public array $extra = [],
    ) {
        foreach ([$totalSpace, $usedSpace, $trashSize ?? 0, $maxFileSize ?? 0, $paidMaxFileSize ?? 0] as $size) {
            if ($size < 0) {
                throw new InvalidValue('Invalid Disk information: sizes cannot be negative.');
            }
        }
    }

    /**
     * Bytes left for new files; zero when the account is over its quota.
     */
    public function freeSpace(): int
    {
        return max(0, $this->totalSpace - $this->usedSpace);
    }
}
