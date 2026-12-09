<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Domain;

use DateTimeImmutable;
use Voyanara\YandexDisk\Disk\Domain\MediaType;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * A resource someone published, seen through its public key.
 */
final readonly class PublicResource
{
    /**
     * @param string $path relative to the published folder: "/" for the folder itself or a published file,
     *                     "/bar/photo.png" inside a folder
     *
     * @throws InvalidValue for an empty name, a path not starting with "/" or a negative size
     */
    public function __construct(
        public string $path,
        public ResourceType $type,
        public string $name,
        public ?DateTimeImmutable $created = null,
        public ?DateTimeImmutable $modified = null,
        public ?int $size = null,
        public ?string $mimeType = null,
        public ?MediaType $mediaType = null,
        public ?string $md5 = null,
        public ?string $sha256 = null,
    ) {
        if ($name === '' || !str_starts_with($path, '/')) {
            throw new InvalidValue('Invalid public resource: the name is empty or the path does not start with "/".');
        }

        if ($size !== null && $size < 0) {
            throw new InvalidValue('Invalid public resource: the size cannot be negative.');
        }
    }

    public function isFolder(): bool
    {
        return $this->type === ResourceType::Folder;
    }
}
