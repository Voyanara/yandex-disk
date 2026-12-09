<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * A path on the user's Disk or in the application folder, normalised to "disk:/a/b" or "app:/a/b".
 *
 * "/a/b" and "a/b" mean "disk:/a/b"; the trailing slash is dropped; schemes are case-insensitive ("APP:/a" is
 * "app:/a"). Trash paths are {@see TrashPath}; shared disks ("vd:") are not supported yet.
 */
final readonly class Path
{
    private const string KIND = 'Disk path';

    private function __construct(public string $value) {}

    /**
     * @throws InvalidValue for an empty path, a scheme not followed by "/", empty names, "." or "..", control
     *                      characters, invalid UTF-8, names over 255 or paths over 32760 characters, Trash and
     *                      shared disk paths
     */
    public static function fromString(string $path): self
    {
        if ($path === '') {
            throw PathRules::invalid(self::KIND, $path, 'the path is empty');
        }

        $scheme = preg_match('/\A(disk|app|trash|vd):/i', $path, $match) === 1 ? strtolower($match[1]) : null;
        if ($scheme === 'trash') {
            throw PathRules::invalid(self::KIND, $path, 'use TrashPath for the Trash');
        }

        if ($scheme === 'vd') {
            throw PathRules::invalid(self::KIND, $path, 'shared disks are not supported yet');
        }

        $rest = $scheme === null ? $path : substr($path, \strlen($scheme) + 1);
        if ($scheme !== null && $rest !== '' && !str_starts_with($rest, '/')) {
            throw PathRules::invalid(self::KIND, $path, \sprintf('expected "/" after "%s:"', $scheme));
        }

        return new self(($scheme ?? 'disk') . ':' . PathRules::normalise($rest, 255, self::KIND, $path));
    }

    public function isRoot(): bool
    {
        return str_ends_with($this->value, ':/');
    }

    public function isAppFolder(): bool
    {
        return str_starts_with($this->value, 'app:');
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    /**
     * The folder that holds this path; null for a root.
     */
    public function parent(): ?self
    {
        if ($this->isRoot()) {
            return null;
        }

        $cut = (int) strrpos($this->value, '/');
        $colon = (int) strpos($this->value, ':');

        return new self($cut === $colon + 1 ? substr($this->value, 0, $cut + 1) : substr($this->value, 0, $cut));
    }

    /**
     * The path without its scheme: "disk:/a/b" gives "/a/b", a root gives "/".
     */
    public function relative(): string
    {
        return substr($this->value, (int) strpos($this->value, ':') + 1);
    }

    /**
     * The last name of the path; "" for a root.
     */
    public function name(): string
    {
        return substr($this->value, (int) strrpos($this->value, '/') + 1);
    }

    /**
     * A path below this one: "/a" and "b/c.txt" give "disk:/a/b/c.txt". The result follows the same rules, so
     * "..", empty names and control characters are refused.
     *
     * @throws InvalidValue
     */
    public function child(string $relative): self
    {
        $relative = trim($relative, '/');

        return $relative === '' ? $this : self::fromString(rtrim($this->value, '/') . '/' . $relative);
    }

    /**
     * Whether this path lies strictly below $folder (a folder is not inside itself).
     */
    public function isInside(self $folder): bool
    {
        return str_starts_with($this->value, rtrim($folder->value, '/') . '/') && !$this->equals($folder);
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
