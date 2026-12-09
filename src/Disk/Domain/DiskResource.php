<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

use DateTimeImmutable;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * A file or folder on the Disk (object Resource of the API).
 *
 * Links that work as credentials (download "file", "preview", public links) are not kept: use the transfer and
 * publication methods of the SDK for them.
 */
final readonly class DiskResource
{
    /**
     * @param Path                                   $path             where the API says the resource is; for a token
     *                                                                 limited to the application folder the API
     *                                                                 answers "disk:/Приложения/<app>/…" for "app:/…"
     * @param int|null                               $size             bytes; files only
     * @param string|null                            $mimeType         files only
     * @param MediaType|null                         $mediaType        files only
     * @param string|null                            $md5              hex, files only
     * @param string|null                            $sha256           hex, files only
     * @param bool                                   $isPublished      whether the resource has a public link
     * @param array<array-key, scalar|null>          $customProperties attributes set by the application; a name made
     *                                                                 of digits is an integer key in PHP
     * @param string|null                            $resourceId       stable identifier, survives renaming
     * @param int|null                               $revision         revision of the Disk at the last change
     *
     * @throws InvalidValue for an empty name or a negative size
     */
    public function __construct(
        public Path $path,
        public ResourceType $type,
        public string $name,
        public DateTimeImmutable $created,
        public DateTimeImmutable $modified,
        public ?int $size = null,
        public ?string $mimeType = null,
        public ?MediaType $mediaType = null,
        public ?string $md5 = null,
        public ?string $sha256 = null,
        public bool $isPublished = false,
        public array $customProperties = [],
        public ?string $resourceId = null,
        public ?int $revision = null,
    ) {
        if ($name === '') {
            throw new InvalidValue('Invalid resource: the name is empty.');
        }

        if ($size !== null && $size < 0) {
            throw new InvalidValue('Invalid resource: the size cannot be negative.');
        }
    }

    public function isFile(): bool
    {
        return $this->type === ResourceType::File;
    }

    public function isFolder(): bool
    {
        return $this->type === ResourceType::Folder;
    }
}
