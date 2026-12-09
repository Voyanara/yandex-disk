<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Laravel;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use Voyanara\YandexDisk\Shared\Application\ExponentialBackoff;
use Voyanara\YandexDisk\Shared\Application\NoRetry;
use Voyanara\YandexDisk\Shared\Application\RetryPolicy;

/**
 * Typed reading of config/yandex-disk.php and of the options of a disk. Values from .env arrive as strings, so
 * numbers and flags are accepted as text too; anything else fails with the name of the option (never its value).
 *
 * @internal
 */
final readonly class Settings
{
    public function __construct(
        private Repository $config,
    ) {}

    /**
     * The token of the package, or null when it is not set or empty.
     *
     * @throws InvalidArgumentException when it is not a string
     */
    public function token(): ?string
    {
        return self::optionalToken($this->config->get('yandex-disk.token'), 'yandex-disk.token');
    }

    /**
     * Whether a token of a disk is the token of the package; a package token of a wrong type is simply another one.
     */
    public function isPackageToken(#[\SensitiveParameter] string $token): bool
    {
        return $this->config->get('yandex-disk.token') === $token;
    }

    /**
     * The folder that holds the files of a disk: "app:/…" (the application folder), "disk:/…" or "/…" (the whole Disk).
     *
     * @param mixed $ofDisk the "root" option of a disk; null for the package option
     *
     * @throws InvalidArgumentException when it is not a string or has no scheme and no leading slash ("backups" would
     *                                  silently mean the whole Disk)
     */
    public function root(mixed $ofDisk = null): string
    {
        [$value, $option] = $ofDisk === null ? [$this->config->get('yandex-disk.root'), 'yandex-disk.root'] : [$ofDisk, 'root of the disk'];
        $root = $this->text($value, $option, 'app:/');

        return preg_match('~\A(?:(?:app|disk):)?/~i', $root) === 1
            ? $root
            : throw self::invalid($option, 'a folder starting with app:/ (the application folder), disk:/ or / (the whole Disk)');
    }

    /**
     * The "prefix" option of a disk (Laravel's scoped disks set it): a folder inside the root, "" for none.
     *
     * @throws InvalidArgumentException when it is not a string
     */
    public function prefix(mixed $ofDisk): string
    {
        return $this->text($ofDisk, 'prefix of the disk', '');
    }

    /**
     * The "read-only" option of a disk.
     *
     * @throws InvalidArgumentException when it is not a flag
     */
    public function readOnly(mixed $ofDisk): bool
    {
        return $this->flag($ofDisk, 'read-only of the disk');
    }

    /**
     * @throws InvalidArgumentException when it is not a flag
     */
    public function trash(mixed $ofDisk = null): bool
    {
        return $ofDisk === null
            ? $this->flag($this->config->get('yandex-disk.trash'), 'yandex-disk.trash')
            : $this->flag($ofDisk, 'trash of the disk');
    }

    /**
     * @throws InvalidArgumentException for a malformed option or impossible values
     */
    public function retry(): RetryPolicy
    {
        // All three are read even for one attempt, so a typo does not wait for the day repetitions are switched on.
        $attempts = $this->integer($this->config->get('yandex-disk.retry.attempts'), 'yandex-disk.retry.attempts', 3);
        $baseDelay = $this->number($this->config->get('yandex-disk.retry.base_delay'), 'yandex-disk.retry.base_delay', 0.5);
        $maxDelay = $this->number($this->config->get('yandex-disk.retry.max_delay'), 'yandex-disk.retry.max_delay', 30.0);
        if ($attempts === 1) {
            return new NoRetry();
        }

        try {
            return new ExponentialBackoff($attempts, $baseDelay, $maxDelay);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException('Invalid option yandex-disk.retry: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @throws InvalidArgumentException when it is not a number
     */
    public function operationTimeout(): float
    {
        return $this->number($this->config->get('yandex-disk.operation_timeout'), 'yandex-disk.operation_timeout', 600.0);
    }

    /**
     * @throws InvalidArgumentException when it is not a string
     */
    public static function tokenOfDisk(mixed $value): ?string
    {
        return self::optionalToken($value, 'token of the disk');
    }

    private static function optionalToken(mixed $value, string $option): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!\is_string($value)) {
            throw self::invalid($option, 'a string');
        }

        return $value;
    }

    private function text(mixed $value, string $option, string $default): string
    {
        if ($value === null) {
            return $default;
        }

        if (!\is_string($value)) {
            throw self::invalid($option, 'a string');
        }

        return $value;
    }

    private function flag(mixed $value, string $option): bool
    {
        if ($value === null) {
            return false;
        }

        $flag = \is_bool($value) || \is_int($value) || \is_string($value)
            ? filter_var($value, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE)
            : null;

        return $flag ?? throw self::invalid($option, 'true or false');
    }

    private function integer(mixed $value, string $option, int $default): int
    {
        if ($value === null) {
            return $default;
        }

        $integer = \is_int($value) || \is_string($value) ? filter_var($value, \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) : null;

        return $integer ?? throw self::invalid($option, 'a whole number');
    }

    private function number(mixed $value, string $option, float $default): float
    {
        if ($value === null) {
            return $default;
        }

        if (\is_int($value) || \is_float($value) || (\is_string($value) && is_numeric($value))) {
            return (float) $value;
        }

        throw self::invalid($option, 'a number');
    }

    private static function invalid(string $option, string $expected): InvalidArgumentException
    {
        return new InvalidArgumentException(\sprintf('Invalid option %s of Yandex Disk: expected %s.', $option, $expected));
    }
}
