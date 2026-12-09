<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Validation and normalisation shared by {@see Path} and {@see TrashPath}.
 *
 * Limits (https://yandex.ru/dev/disk-api/doc/ru/reference/upload): a name up to 255 characters, a path up to 32760
 * characters, counted in Unicode code points without the scheme. For "app:/" the server adds its own prefix, so a path
 * accepted here may still be too long for the server. The API does not resolve "." and ".." (a test run against the
 * live API, 08.12.2026), so such segments are refused instead of being sent as literal names.
 *
 * @internal
 */
final class PathRules
{
    private const int MAX_PATH_LENGTH = 32760;

    /**
     * Turns the part after the scheme into "/a/b" (or "/" for the root).
     *
     * @param string   $rest          path without the scheme: "", "/", "a/b", "/a/b/"
     * @param int|null $maxNameLength null when names may be longer (the Trash appends a suffix)
     * @param string   $kind          "Disk path" or "Trash path", for the message
     * @param string   $original      the path as the caller gave it, for the message
     *
     * @throws InvalidValue
     */
    public static function normalise(string $rest, ?int $maxNameLength, string $kind, string $original): string
    {
        // UTF-8 needs at most 4 bytes per character: anything longer cannot fit and is refused before any work.
        if (\strlen($rest) > 4 * self::MAX_PATH_LENGTH + 1) {
            throw self::invalid($kind, $original, \sprintf('the path is longer than %d characters', self::MAX_PATH_LENGTH));
        }

        if (!mb_check_encoding($rest, 'UTF-8')) {
            throw self::invalid($kind, $original, 'not valid UTF-8');
        }

        if (preg_match('/[\x00-\x1F\x7F\x{80}-\x{9F}]/u', $rest) === 1) {
            throw self::invalid($kind, $original, 'control characters are not allowed');
        }

        if ($rest === '' || $rest === '/') {
            return '/';
        }

        $body = str_ends_with($rest, '/') ? substr($rest, 0, -1) : $rest;
        $body = str_starts_with($body, '/') ? substr($body, 1) : $body;

        $normalised = '/' . $body;
        if (mb_strlen($normalised) > self::MAX_PATH_LENGTH) {
            throw self::invalid($kind, $original, \sprintf('the path is longer than %d characters', self::MAX_PATH_LENGTH));
        }

        foreach (explode('/', $body) as $name) {
            if ($name === '') {
                throw self::invalid($kind, $original, 'empty names (double slashes) are not allowed');
            }

            if ($name === '.' || $name === '..') {
                throw self::invalid($kind, $original, '"." and ".." are not allowed');
            }

            if ($maxNameLength !== null && mb_strlen($name) > $maxNameLength) {
                throw self::invalid($kind, $original, \sprintf('a name is longer than %d characters', $maxNameLength));
            }
        }

        return $normalised;
    }

    public static function invalid(string $kind, string $value, string $reason): InvalidValue
    {
        $shown = mb_check_encoding($value, 'UTF-8') ? mb_substr($value, 0, 100) : '(not UTF-8)';
        $shown = (string) preg_replace('/[\x00-\x1F\x7F]/', '?', $shown);

        return new InvalidValue(\sprintf('Invalid %s "%s": %s.', $kind, $shown, $reason));
    }
}
