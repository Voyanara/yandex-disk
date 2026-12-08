<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

/**
 * 429: too many requests. The documentation promises no Retry-After header; when the API sends one, its value is kept.
 */
final class RateLimitExceeded extends ApiRequestFailed
{
    /**
     * @param array<array-key, mixed> $payload
     * @param int|null             $retryAfter seconds to wait according to Retry-After, null when the header is absent
     */
    public function __construct(
        int $status,
        ?string $error,
        ?string $description,
        ?string $apiMessage,
        array $payload,
        string $operation,
        bool $outcomeUnknown = false,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($status, $error, $description, $apiMessage, $payload, $operation, $outcomeUnknown);
    }

    protected function hint(): string
    {
        return $this->retryAfter === null ? '' : \sprintf(' Retry after %d s.', $this->retryAfter);
    }
}
