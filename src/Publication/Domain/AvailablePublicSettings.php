<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Domain;

/**
 * Which access settings the owner of the token may give to a resource.
 *
 * @see https://yandex.ru/dev/disk-api/doc/ru/reference/public-settings-get-available
 */
final readonly class AvailablePublicSettings
{
    /**
     * @param list<PublicRight>    $permissions          rights that may be given
     * @param string|null          $addressAccessSharing to whom personal access may be given ("all" in the docs)
     * @param bool|null            $useSharing           whether sharing is allowed at all
     * @param string|null          $macroSharing         to whom access by link may be given ("all" in the docs)
     * @param array<string, mixed> $extra                other fields of the answer, such as "default"
     */
    public function __construct(
        public array $permissions,
        public ?string $addressAccessSharing = null,
        public ?bool $useSharing = null,
        public ?string $macroSharing = null,
        public array $extra = [],
    ) {}

    public function allows(PublicRight $right): bool
    {
        return \in_array($right, $this->permissions, true);
    }
}
