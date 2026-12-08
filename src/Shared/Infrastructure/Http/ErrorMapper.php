<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure\Http;

use DateTimeImmutable;
use DateTimeZone;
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
    private const int MAX_RETRY_AFTER = 999_999_999;

    /** Statuses after which a changing request may have been applied: the server failed while processing it. */
    private const array UNCERTAIN_STATUSES = [500, 502, 503, 504];

    public function __construct(private ClockInterface $clock) {}

    /**
     * @param string $operation      "METHOD /path" of the request, without the query
     * @param bool   $outcomeUnknown whether the request changes data and was sent; the outcome is reported as unknown
     *                               only for 500, 502, 503 and 504
     *
     * @throws LogicException for a status below 400
     */
    public function toException(ResponseInterface $response, string $operation, bool $outcomeUnknown = false): ApiRequestFailed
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
        ];

        return match (true) {
            $status === 401 => new Unauthorized(...$common),
            $status === 404 => new NotFound(...$common),
            $status === 409 => new Conflict(...$common),
            $status === 429 => new RateLimitExceeded(...$common, retryAfter: $this->retryAfter($response)),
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
     * Seconds from Retry-After, or null when the header is absent or malformed (RFC 9110 §10.2.3: delay-seconds or
     * an HTTP date in IMF-fixdate, RFC 850 or asctime form; dates are checked strictly, so a wrong weekday or an
     * overflowing field is refused instead of being shifted by days).
     */
    private function retryAfter(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeader('Retry-After')[0] ?? '');

        if (preg_match('/\A\d+\z/', $value) === 1) {
            $digits = ltrim($value, '0');

            return \strlen($digits) > 9 ? self::MAX_RETRY_AFTER : (int) $digits;
        }

        $date = $this->httpDate($value);

        return $date instanceof \DateTimeImmutable ? max(0, $date->getTimestamp() - $this->clock->now()->getTimestamp()) : null;
    }

    private function httpDate(string $value): ?DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');

        foreach (['D, d M Y H:i:s \G\M\T', 'l, d-M-y H:i:s \G\M\T'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value, $utc);
            if ($date !== false && $date->format($format) === $value) {
                return $date;
            }
        }

        // asctime: "Wed Dec  9 10:02:00 2026", the day padded with a space.
        $date = DateTimeImmutable::createFromFormat('!D M j H:i:s Y', (string) preg_replace('/ +/', ' ', $value), $utc);
        if ($date === false) {
            return null;
        }

        $asctime = $date->format('D M ') . str_pad($date->format('j'), 2, ' ', \STR_PAD_LEFT) . $date->format(' H:i:s Y');

        return $asctime === $value ? $date : null;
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
