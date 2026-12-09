<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

use DateTimeImmutable;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * A file or folder in the Trash.
 */
final readonly class TrashedResource
{
    /**
     * @param TrashPath              $path       where it is in the Trash: "trash:/name_<hash>", the path to restore or
     *                                           delete it with
     * @param string                 $name       the original name, without the suffix
     * @param string|null            $originPath where it was before deletion ("disk:/foo/cat.png"), as the API gives it
     * @param DateTimeImmutable|null $deleted    when it was moved to the Trash
     *
     * @throws InvalidValue for an empty name or a negative size
     */
    public function __construct(
        public TrashPath $path,
        public ResourceType $type,
        public string $name,
        public ?string $originPath = null,
        public ?DateTimeImmutable $deleted = null,
        public ?DateTimeImmutable $created = null,
        public ?DateTimeImmutable $modified = null,
        public ?int $size = null,
        public ?string $mimeType = null,
        public ?string $md5 = null,
    ) {
        if ($name === '') {
            throw new InvalidValue('Invalid resource in the Trash: the name is empty.');
        }

        if ($size !== null && $size < 0) {
            throw new InvalidValue('Invalid resource in the Trash: the size cannot be negative.');
        }
    }

    public function isFolder(): bool
    {
        return $this->type === ResourceType::Folder;
    }
}
