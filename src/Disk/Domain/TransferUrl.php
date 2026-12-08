<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

use LogicException;
use SensitiveParameterValue;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Domain\YandexHosts;

/**
 * An upload or download link returned by the API. It works as a short-lived credential (an upload link lives
 * 30 minutes), so dumps, encoders and error messages show only its host. It is always requested without the token.
 */
final readonly class TransferUrl
{
    private function __construct(
        private SensitiveParameterValue $url,
        private string $host,
    ) {}

    /**
     * @throws InvalidValue when the link does not point to a Yandex upload, download or storage host over https
     */
    public static function fromString(#[\SensitiveParameter] string $url): self
    {
        $host = YandexHosts::transferHost($url);
        if ($host === null) {
            $foreign = YandexHosts::host($url);

            throw new InvalidValue(\sprintf(
                'Refusing a transfer link to %s: only Yandex Disk upload and download hosts over https are allowed.',
                $foreign === null ? 'an unsafe address' : '"' . $foreign . '"',
            ));
        }

        return new self(new SensitiveParameterValue($url), $host);
    }

    public function value(): string
    {
        $url = $this->url->getValue();
        \assert(\is_string($url));

        return $url;
    }

    public function host(): string
    {
        return $this->host;
    }

    /**
     * @return array{host: string}
     */
    public function __debugInfo(): array
    {
        return ['host' => $this->host];
    }

    /**
     * @return never
     */
    public function __serialize(): array
    {
        throw new LogicException('A transfer link must not be serialized: it expires and works as a credential.');
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): never
    {
        throw new LogicException('A transfer link must not be unserialized.');
    }
}
