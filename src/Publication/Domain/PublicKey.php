<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Domain;

use LogicException;
use SensitiveParameterValue;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * The public key of a published resource or its public link (https://yadi.sk/d/…, https://disk.yandex.ru/d/…).
 *
 * Hosts are not restricted: the SDK never connects to the link, it only passes it to cloud-api.yandex.net.
 * Anyone who has the key can read the resource, so dumps, encoders and errors show only the host of a link or the
 * start of a raw key.
 */
final readonly class PublicKey
{
    private const int MAX_BYTES = 2048;

    private function __construct(
        private SensitiveParameterValue $key,
    ) {}

    /**
     * @throws InvalidValue for an empty key, a key over 2048 bytes, invalid UTF-8, whitespace or control characters;
     *                      for anything with a scheme other than an http(s) link with a host and without
     *                      a user name or password (so "javascript:" and "data:" are refused)
     */
    public static function fromString(#[\SensitiveParameter] string $key): self
    {
        if ($key === '' || \strlen($key) > self::MAX_BYTES || !mb_check_encoding($key, 'UTF-8')
            || preg_match('/[\s\x00-\x1F\x7F]/u', $key) !== 0) {
            throw new InvalidValue(\sprintf(
                'Invalid public key or link: expected 1 to %d bytes of UTF-8 without spaces or control characters.',
                self::MAX_BYTES,
            ));
        }

        if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $key) === 1 && !self::isAcceptableLink($key)) {
            throw new InvalidValue('Invalid public link: expected an http(s) address with a host and without a user name or password.');
        }

        return new self(new SensitiveParameterValue($key));
    }

    public function value(): string
    {
        $key = $this->key->getValue();
        \assert(\is_string($key));

        return $key;
    }

    /**
     * @return array{key: string}
     */
    public function __debugInfo(): array
    {
        $key = $this->value();
        $parts = parse_url($key);
        $shown = \is_array($parts) && isset($parts['scheme'], $parts['host'])
            ? $parts['scheme'] . '://' . $parts['host'] . '/…'
            : mb_substr($key, 0, 4) . '…';

        return ['key' => $shown];
    }

    /**
     * @return never
     */
    public function __serialize(): array
    {
        throw new LogicException('A public key must not be serialized: it gives access to the resource.');
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): never
    {
        throw new LogicException('A public key must not be unserialized.');
    }

    private static function isAcceptableLink(string $key): bool
    {
        $parts = parse_url($key);

        return \is_array($parts)
            && \in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && str_contains($key, '://')
            && ($parts['host'] ?? '') !== ''
            && !isset($parts['user'])
            && !isset($parts['pass']);
    }
}
