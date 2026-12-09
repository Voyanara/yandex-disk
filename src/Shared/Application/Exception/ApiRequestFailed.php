<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

/**
 * The API answered with an error status (4xx or 5xx). getCode() returns the status.
 *
 * The documented body is {"error": "<code>", "description": "<technical text>", "message": "<localised text>"}
 * (https://yandex.ru/dev/disk-api/doc/ru/reference/response-objects); any of the fields may be missing, for example
 * when a balancer answers. Subclasses exist only where callers branch or extra data is available; everything else is
 * {@see ApiError}.
 *
 * The message is cleaned (queries of URLs removed) and short. The properties keep the raw strings of the server (they
 * may contain control characters and paths of the user), and $payload may contain personal data (login, uid of a
 * blocked user): do not print them unescaped.
 */
abstract class ApiRequestFailed extends YandexDiskFailed implements OutcomeMayBeUnknown
{
    /** "METHOD /path" of the request, without the query. */
    public readonly string $operation;

    /**
     * @param int                      $status         HTTP status code
     * @param string|null              $error          machine-readable code, e.g. "DiskNotFoundError"
     * @param string|null              $description    technical description in English
     * @param string|null              $apiMessage     human-readable message, localised by the API
     * @param array<array-key, mixed>  $payload        the decoded body, including undocumented fields
     * @param string                   $operation      "METHOD /path" of the request, without the query
     * @param bool                     $outcomeUnknown true when the request may have been applied
     * @param int|null                 $retryAfter     seconds the server asked to wait (Retry-After of 429 and 503)
     */
    public function __construct(
        public readonly int $status,
        public readonly ?string $error,
        public readonly ?string $description,
        public readonly ?string $apiMessage,
        public readonly array $payload,
        string $operation,
        private readonly bool $outcomeUnknown = false,
        public readonly ?int $retryAfter = null,
    ) {
        $this->operation = MessageText::clean($operation, 100);
        $details = rtrim(MessageText::clean(MessageText::withoutQueries($description ?? $apiMessage ?? ''), 200), '. ');

        parent::__construct(\sprintf(
            'Yandex Disk API: HTTP %d%s at %s: %s.%s%s%s',
            $status,
            $error === null ? '' : ' ' . MessageText::clean($error, 100),
            $this->operation,
            $details === '' ? 'no details in the response' : $details,
            $outcomeUnknown ? ' The request may have been applied: check the state before repeating it.' : '',
            $retryAfter === null ? '' : \sprintf(' Retry after %d s.', $retryAfter),
            $this->hint(),
        ), $status);
    }

    public function isOutcomeUnknown(): bool
    {
        return $this->outcomeUnknown;
    }

    /**
     * Advice appended to the message.
     */
    protected function hint(): string
    {
        return '';
    }
}
