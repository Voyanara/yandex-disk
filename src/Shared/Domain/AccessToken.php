<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Domain;

use LogicException;
use SensitiveParameterValue;

/**
 * OAuth token of Yandex ID.
 *
 * The value lives in a {@see SensitiveParameterValue}, so it does not show up in var_dump, print_r, var_export,
 * array casts, json_encode, Symfony VarDumper (Laravel dd()), PHPUnit failure messages or exception traces.
 * The only way to read it is {@see reveal()}, used when the Authorization header is built.
 */
final readonly class AccessToken
{
    private function __construct(
        private SensitiveParameterValue $token,
    ) {}

    /**
     * @throws InvalidValue when the token is empty, longer than 1024 characters or contains anything but
     *                      printable ASCII without spaces (this also blocks header injection and a trailing
     *                      line feed left by a token file)
     */
    public static function fromString(#[\SensitiveParameter] string $token): self
    {
        if (preg_match('/\A[\x21-\x7E]{1,1024}\z/', $token) !== 1) {
            throw new InvalidValue('Invalid access token: expected 1 to 1024 printable ASCII characters without spaces.');
        }

        return new self(new SensitiveParameterValue($token));
    }

    public function reveal(): string
    {
        $token = $this->token->getValue();
        \assert(\is_string($token));

        return $token;
    }

    /**
     * Shows the last four characters of a long token (enough to tell tokens apart in a log), nothing of a short one.
     *
     * @return array{token: string}
     */
    public function __debugInfo(): array
    {
        $token = $this->reveal();

        return ['token' => \strlen($token) >= 32 ? '…' . substr($token, -4) : '…'];
    }

    /**
     * @return never
     */
    public function __serialize(): array
    {
        throw new LogicException('An access token must not be serialized.');
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): never
    {
        throw new LogicException('An access token must not be unserialized.');
    }
}
