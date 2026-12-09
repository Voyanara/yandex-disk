<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure\Http;

/**
 * A successful answer of the API: the status and the decoded JSON object, or null for 204 and an empty body.
 *
 * @internal
 */
final readonly class ApiAnswer
{
    /**
     * @param array<array-key, mixed>|null $data
     */
    public function __construct(
        public int $status,
        public ?array $data,
    ) {}
}
