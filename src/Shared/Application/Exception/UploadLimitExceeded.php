<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

/**
 * 413 (the file is larger than the account allows, UPLOAD_FILE_SIZE_LIMIT_EXCEEDED) or 423 with the monthly upload
 * limit (UPLOAD_TRAFFIC_LIMIT_EXCEEDED). Other 423 answers (a locked resource, maintenance) are {@see ApiError}.
 * The maximum file size of the account is in GET /v1/disk, field max_file_size.
 */
final class UploadLimitExceeded extends ApiRequestFailed
{
    /**
     * @param array<array-key, mixed> $payload
     * @param string|null          $reason the "reason" field of UploadLimitExceededWithDetails (Swagger), if sent
     * @param int|null             $limit  the "limit" field, if sent
     */
    public function __construct(
        int $status,
        ?string $error,
        ?string $description,
        ?string $apiMessage,
        array $payload,
        string $operation,
        bool $outcomeUnknown = false,
        ?int $retryAfter = null,
        public readonly ?string $reason = null,
        public readonly ?int $limit = null,
    ) {
        parent::__construct($status, $error, $description, $apiMessage, $payload, $operation, $outcomeUnknown, $retryAfter);
    }

    protected function hint(): string
    {
        return \sprintf(
            ' The file size or the monthly upload limit of the account is reached%s; the maximum file size is max_file_size in GET /v1/disk.',
            $this->limit === null ? '' : ' (limit ' . $this->limit . ')',
        );
    }
}
