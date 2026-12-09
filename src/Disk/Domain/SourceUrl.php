<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

use SensitiveParameterValue;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * A link on the internet the Disk downloads a file from (upload-ext). It may be a presigned link, so dumps do not
 * show it.
 *
 * @see https://yandex.ru/dev/disk-api/doc/ru/reference/upload-ext
 */
final readonly class SourceUrl
{
    private function __construct(private SensitiveParameterValue $value) {}

    /**
     * @throws InvalidValue for a link that is not http(s), has no host, has credentials, spaces or control characters
     */
    public static function fromString(#[\SensitiveParameter] string $url): self
    {
        $parts = preg_match('/[\s\x00-\x1F\x7F]/', $url) === 1 || !mb_check_encoding($url, 'UTF-8') ? false : parse_url($url);
        if (
            !\is_array($parts)
            || !\in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw new InvalidValue('Invalid source link: expected an http or https link with a host, without credentials, spaces or control characters.');
        }

        return new self(new SensitiveParameterValue($url));
    }

    public function value(): string
    {
        $value = $this->value->getValue();
        \assert(\is_string($value));

        return $value;
    }

    /**
     * @return array{value: string}
     */
    public function __debugInfo(): array
    {
        return ['value' => '(hidden)'];
    }
}
