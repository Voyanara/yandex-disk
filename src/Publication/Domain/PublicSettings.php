<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Domain;

/**
 * Access settings of one of your published resources. The API also returns the password in plain text; the SDK keeps
 * only whether one is set.
 *
 * @see https://yandex.ru/dev/disk-api/doc/ru/reference/public-settings-get
 */
final readonly class PublicSettings
{
    /**
     * @param int|null           $availableUntil the link lifetime as the API reports it (null: no limit)
     * @param list<PublicAccess> $accesses
     */
    public function __construct(
        public ?int $availableUntil,
        public array $accesses,
        public bool $hasPassword,
    ) {}
}
