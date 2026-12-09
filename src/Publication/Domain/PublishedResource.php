<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Domain;

use DateTimeImmutable;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * One of your resources with a public link. The key and the link give access to it, so dumps show only their start.
 */
final readonly class PublishedResource
{
    /**
     * @param PublicKey      $publicKey for the public methods (PublicResources)
     * @param PublicKey|null $publicUrl the link to share, "https://yadi.sk/…"
     *
     * @throws InvalidValue for an empty name or a negative size
     */
    public function __construct(
        public Path $path,
        public ResourceType $type,
        public string $name,
        public PublicKey $publicKey,
        public ?PublicKey $publicUrl = null,
        public ?DateTimeImmutable $modified = null,
        public ?int $size = null,
    ) {
        if ($name === '') {
            throw new InvalidValue('Invalid published resource: the name is empty.');
        }

        if ($size !== null && $size < 0) {
            throw new InvalidValue('Invalid published resource: the size cannot be negative.');
        }
    }
}
