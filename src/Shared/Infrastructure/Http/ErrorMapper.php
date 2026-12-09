<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure\Http;

use LogicException;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiError;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\InsufficientStorage;
use Voyanara\YandexDisk\Shared\Application\Exception\NotFound;
use Voyanara\YandexDisk\Shared\Application\Exception\RateLimitExceeded;
use Voyanara\YandexDisk\Shared\Application\Exception\Unauthorized;
use Voyanara\YandexDisk\Shared\Application\Exception\UploadLimitExceeded;

/**
 * Turns an error response of the API or of the uploader into an exception.
 *
 * The body is read up to 64 KiB and decoded to a depth of 16. Anything else — HTML of a balancer, an empty, too large,
 * too deep, unreadable or failing body — leaves the error fields empty: the status still selects the class, and a
 * problem with the body never replaces the error of the API.
 *
 * @internal
 */
final readonly class ErrorMapper
{
    private const int MAX_BODY_BYTES = 65536;
    private const int MAX_JSON_DEPTH = 16;
    private const string TRAFFIC_LIMIT = 'UPLOAD_TRAFFIC_LIMIT_EXCEEDED';

    /** Statuses after which a changing request may have been applied: the server failed while processing it. */
    private const array UNCERTAIN_STATUSES = [500, 502, 503, 504];

    private RetryAfter $retryAfter;

    public function __construct(ClockInterface $clock)
    {
        $this->retryAfter = new RetryAfter($clock);
    }

    /**
     * @param string $operation      "METHOD /path" of the request, without the query
     * @param bool   $outcomeUnknown whether the request changes data and was sent; the outcome is reported as unknown
     *                               only for 500, 502, 503 and 504
     * @param bool   $fromTransferHost   the answer came from an uploader or downloader: 401 there is about the link,
     *                                   not the token, so it is not reported as Unauthorized
     *
     * @throws LogicException for a status below 400
     */
    public function toException(ResponseInterface $response, string $operation, bool $outcomeUnknown = false, bool $fromTransferHost = false): ApiRequestFailed
    {
        $status = $response->getStatusCode();
        if ($status < 400) {
            throw new LogicException(\sprintf('HTTP %d is not an error status.', $status));
        }

        $payload = $this->payload($response);
        $common = [
            'status' => $status,
            'error' => $this->text($payload, 'error'),
            'description' => $this->text($payload, 'description'),
            'apiMessage' => $this->text($payload, 'message'),
            'payload' => $payload,
            'operation' => $operation,
            'outcomeUnknown' => $outcomeUnknown && \in_array($status, self::UNCERTAIN_STATUSES, true),
            'retryAfter' => $status === 429 || $status === 503 ? $this->retryAfter->seconds($response) : null,
        ];

        return match (true) {
            $status === 401 && !$fromTransferHost => new Unauthorized(...$common),
            $status === 404 => new NotFound(...$common),
            $status === 409 => new Conflict(...$common),
            $status === 429 => new RateLimitExceeded(...$common),
            $status === 507 => new InsufficientStorage(...$common),
            $status === 413, $status === 423 && $this->isUploadLimit($payload) => new UploadLimitExceeded(
                ...$common,
                reason: $this->text($payload, 'reason'),
                limit: $this->limit($payload['limit'] ?? null),
            ),
            default => new ApiError(...$common),
        };
    }

    /**
     * @return array<array-key, mixed>
     */
    private function payload(ResponseInterface $response): array
    {
        $body = $response->getBody();

        try {
            if (!$body->isReadable()) {
                return [];
            }

            if ($body->isSeekable()) {
                $body->rewind();
            }

            $raw = '';
            while (!$body->eof() && \strlen($raw) <= self::MAX_BODY_BYTES) {
                $chunk = $body->read(self::MAX_BODY_BYTES + 1 - \strlen($raw));
                if ($chunk === '') {
                    break;
                }

                $raw .= $chunk;
            }
        } catch (Throwable) {
            return [];
        }

        if ($raw === '' || \strlen($raw) > self::MAX_BODY_BYTES) {
            return [];
        }

        $decoded = json_decode($raw, true, self::MAX_JSON_DEPTH, \JSON_BIGINT_AS_STRING);

        return \is_array($decoded) && !array_is_list($decoded) ? $decoded : [];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function isUploadLimit(array $payload): bool
    {
        return ($payload['error'] ?? null) === self::TRAFFIC_LIMIT
            || ($payload['reason'] ?? null) === self::TRAFFIC_LIMIT
            || $this->limit($payload['limit'] ?? null) !== null;
    }

    /**
     * A non-negative integer from a JSON number, an integral float or a numeric string (large numbers arrive as
     * strings because of JSON_BIGINT_AS_STRING); null when it does not fit into an int.
     */
    private function limit(mixed $value): ?int
    {
        return match (true) {
            \is_int($value) => $value >= 0 ? $value : null,
            \is_float($value) => $value >= 0 && $value < \PHP_INT_MAX && floor($value) === $value ? (int) $value : null,
            \is_string($value) && preg_match('/\A\d{1,19}\z/', $value) === 1 && (string) (int) $value === ltrim($value, '0') => (int) $value,
            default => null,
        };
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function text(array $payload, string $field): ?string
    {
        $value = $payload[$field] ?? null;

        return \is_string($value) && trim($value) !== '' ? $value : null;
    }
}
