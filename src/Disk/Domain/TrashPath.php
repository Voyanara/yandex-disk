<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * A path in the Trash, normalised to "trash:/name_hash/…".
 *
 * Names are not limited to 255 characters: the API appends a "_<hash>" suffix to deleted items.
 */
final readonly class TrashPath
{
    private const string KIND = 'Trash path';

    private function __construct(public string $value) {}

    /**
     * @param string $path "trash:/…" as returned by the Trash listing (scheme in any case), or "/…"
     *
     * @throws InvalidValue for Disk and application folder paths and for malformed paths
     */
    public static function fromString(string $path): self
    {
        $rest = match (true) {
            preg_match('/\Atrash:/i', $path) === 1 => substr($path, \strlen('trash:')),
            str_starts_with($path, '/') => $path,
            default => throw PathRules::invalid(self::KIND, $path, 'expected "trash:/…" or "/…"'),
        };

        if ($rest !== '' && !str_starts_with($rest, '/')) {
            throw PathRules::invalid(self::KIND, $path, 'expected "/" after "trash:"');
        }

        return new self('trash:' . PathRules::normalise($rest, null, self::KIND, $path));
    }

    public function isRoot(): bool
    {
        return $this->value === 'trash:/';
    }

    /**
     * @return array{value: string}
     */
    public function __serialize(): array
    {
        return ['value' => $this->value];
    }

    /**
     * Validates the data again, so a forged serialized string cannot bypass the rules.
     *
     * @param array<mixed> $data
     *
     * @throws InvalidValue
     */
    public function __unserialize(array $data): void
    {
        $value = $data['value'] ?? null;
        $this->value = self::fromString(\is_string($value) ? $value : '')->value;
    }
}
